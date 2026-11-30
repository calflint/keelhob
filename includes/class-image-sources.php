<?php
/**
 * Where a photo comes from.
 *
 * image_search used to be one API call to Openverse. Openverse is excellent and
 * stays the default, but it has two limits that are not its fault:
 *
 * 1. Anonymous callers get 100 requests a minute and 1000 a DAY, for the whole
 *    site. The API says so in its own headers (x-ratelimit-limit-anon_sustained).
 *    A busy agent build can spend that, and when it is spent image_search simply
 *    failed. One free API being down or used up should not stop a site getting
 *    a picture.
 * 2. It indexes openly-licensed work, which is mostly amateur photography. That
 *    is the right trade for a plugin that must work with zero configuration,
 *    and the wrong one for a business home page.
 *
 * So there are four sources now, in two kinds.
 *
 * NO KEY, always available: Openverse, then Wikimedia Commons. Nothing to
 * configure, nothing to sign up for, and the plugin's promise that it works out
 * of the box is unchanged. Commons overlaps Openverse heavily — Openverse
 * indexes Commons — so it adds few NEW pictures. What it adds is a second,
 * independent server with its own rate limit.
 *
 * FREE KEY, only if the owner pastes one in: Pexels, then Pixabay. These are
 * modern stock photography, and both licences allow commercial use with no
 * attribution line required at all. When a key is present they are tried FIRST,
 * because that is the entire reason somebody would configure one.
 *
 * Every source normalises to the same six fields, so the tool's output shape
 * does not change depending on who answered. `license` is always a string ready
 * to print in a caption, because that is a licensing obligation and not a
 * display detail.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Keelhob_Image_Sources
{
    /**
     * Which sources exist, what they need, and what to call them.
     *
     * `needs_key` names the SETTINGS field, not the key. Nothing in this class
     * ever returns a key value; it reads one and puts it in a request header.
     *
     * @return array<string,array{label:string,needs_key:string,signup:string}>
     */
    public static function catalogue(): array
    {
        return [
            'pexels' => [
                'label'     => 'Pexels',
                'needs_key' => 'pexels_api_key',
                'signup'    => 'https://www.pexels.com/api/',
            ],
            'pixabay' => [
                'label'     => 'Pixabay',
                'needs_key' => 'pixabay_api_key',
                'signup'    => 'https://pixabay.com/api/docs/',
            ],
            'openverse' => [
                'label'     => 'Openverse',
                'needs_key' => '',
                'signup'    => '',
            ],
            'wikimedia' => [
                'label'     => 'Wikimedia Commons',
                'needs_key' => '',
                'signup'    => '',
            ],
        ];
    }

    /** Every source id, in the order auto tries them. */
    public static function ids(): array
    {
        return array_keys(self::catalogue());
    }

    /** True when this source can actually be called right now. */
    public static function is_configured(string $id): bool
    {
        $cat = self::catalogue();
        if (!isset($cat[$id])) {
            return false;
        }
        $field = $cat[$id]['needs_key'];
        if ($field === '') {
            return true;
        }
        return self::key($field) !== '';
    }

    /**
     * The order auto uses: keyed sources first when their key is set, then the
     * two that never need one. A source with no key configured is skipped
     * rather than called and refused, so no request goes out that cannot work.
     */
    public static function order(): array
    {
        return array_values(array_filter(self::ids(), [self::class, 'is_configured']));
    }

    /** The configured key for one settings field, or ''. Never logged. */
    private static function key(string $field): string
    {
        $settings = Keelhob::instance()->settings();
        return trim((string) ($settings[$field] ?? ''));
    }

    /**
     * Search one source.
     *
     * Always returns the same shape: success plus results, or success false
     * plus an error. An HTTP failure, a non-2xx code and an empty result set
     * are three different answers, because the caller falls through to the next
     * source on all three but the owner needs to know which happened.
     *
     * @param string $orientation '', 'tall', 'wide' or 'square'.
     * @return array{success:bool,results?:array,error?:string}
     */
    public static function search(string $id, string $query, int $per_page, string $orientation = ''): array
    {
        switch ($id) {
            case 'openverse':
                return self::openverse($query, $per_page, $orientation);
            case 'wikimedia':
                return self::wikimedia($query, $per_page);
            case 'pexels':
                return self::pexels($query, $per_page, $orientation);
            case 'pixabay':
                return self::pixabay($query, $per_page, $orientation);
        }
        return ['success' => false, 'error' => 'Unknown image source "' . $id . '".'];
    }

    // ---- the four sources -------------------------------------------------

    /**
     * Openverse. No key. Creative Commons and public domain, ~700M images,
     * aggregated from Flickr, Commons, NASA, the Smithsonian and more.
     */
    private static function openverse(string $query, int $per_page, string $orientation): array
    {
        $args = [
            'q'         => $query,
            'page_size' => $per_page,
            // NOT 'all'. 'all' includes NonCommercial and NoDerivatives work,
            // and a live check against this API returned a by-nc-nd photo as
            // the FIRST result for "desert dune sunrise". Putting that on a
            // business home page breaks its licence, and cropping it to fit a
            // hero breaks it again -- quietly, with nothing to notice.
            //
            // 'commercial,modification' asks for work that may be used
            // commercially AND altered, which is the only kind safe to put on
            // a site this plugin builds. The same search returned 125 results
            // instead of 240; half the pool, none of it a liability.
            //
            // Wikimedia Commons needs no equivalent filter: its policy already
            // requires that everything hosted there allows both.
            'license_type' => 'commercial,modification',
            'mature'       => 'false',
        ];
        if ($orientation !== '') {
            // Their name for it, not ours. 'tall', 'wide' and 'square' happen
            // to be exactly the values this API takes.
            $args['aspect_ratio'] = $orientation;
        }

        $got = self::get('https://api.openverse.org/v1/images/?' . http_build_query($args));
        if (!$got['ok']) {
            return ['success' => false, 'error' => $got['error']];
        }
        $body = $got['body'];

        $out = [];
        foreach ((array) ($body['results'] ?? []) as $img) {
            $out[] = [
                'title'               => (string) ($img['title'] ?? ''),
                'url'                 => (string) ($img['url'] ?? ''),
                'creator'             => (string) ($img['creator'] ?? ''),
                'license'             => trim(($img['license'] ?? '') . ' ' . ($img['license_version'] ?? '')),
                'source'              => 'openverse',
                'foreign_landing_url' => (string) ($img['foreign_landing_url'] ?? ''),
            ];
        }
        return ['success' => true, 'results' => $out];
    }

    /**
     * Wikimedia Commons. No key. Everything on Commons is freely licensed by
     * policy, so there is no licence filter to apply — but the licence varies
     * per file and MUST be read per file, which is why extmetadata is requested.
     *
     * `filetype:bitmap` keeps out SVG, PDF and video. Namespace 6 is the File
     * namespace. formatversion=2 returns pages as a plain list instead of a map
     * keyed by page id, which is the only reason this reads as simply as it does.
     *
     * Commons has no orientation filter, so one is not sent. A caller that asked
     * for 'tall' still gets results; the alternative is pretending to filter.
     */
    private static function wikimedia(string $query, int $per_page): array
    {
        $args = [
            'action'               => 'query',
            'format'               => 'json',
            'formatversion'        => '2',
            'generator'            => 'search',
            'gsrsearch'            => 'filetype:bitmap ' . $query,
            'gsrnamespace'         => '6',
            'gsrlimit'             => (string) $per_page,
            'prop'                 => 'imageinfo',
            'iiprop'               => 'url|extmetadata',
            'iiurlwidth'           => '1600',
            'iiextmetadatafilter'  => 'LicenseShortName|Artist',
        ];

        $got = self::get('https://commons.wikimedia.org/w/api.php?' . http_build_query($args));
        if (!$got['ok']) {
            return ['success' => false, 'error' => $got['error']];
        }
        $body = $got['body'];

        $out = [];
        foreach ((array) ($body['query']['pages'] ?? []) as $page) {
            $info = (array) (($page['imageinfo'][0]) ?? []);
            if ($info === []) {
                continue;
            }
            $meta = (array) ($info['extmetadata'] ?? []);

            // Artist arrives as HTML — usually a link to a user page. A caption
            // needs the name, not the markup.
            $artist = (string) ($meta['Artist']['value'] ?? '');
            $artist = trim(wp_strip_all_tags($artist));

            $out[] = [
                'title'               => self::commons_title((string) ($page['title'] ?? '')),
                // thumburl is a 1600px render. The original can be 80MB, which
                // is not a thing to sideload into somebody's media library.
                'url'                 => (string) ($info['thumburl'] ?? $info['url'] ?? ''),
                'creator'             => $artist,
                'license'             => trim((string) ($meta['LicenseShortName']['value'] ?? '')),
                'source'              => 'wikimedia',
                'foreign_landing_url' => (string) ($info['descriptionurl'] ?? ''),
            ];
        }
        return ['success' => true, 'results' => $out];
    }

    /** "File:006 Dune 45 at sunrise.jpg" -> "006 Dune 45 at sunrise". */
    private static function commons_title(string $title): string
    {
        if (stripos($title, 'File:') === 0) {
            $title = substr($title, 5);
        }
        $title = (string) preg_replace('/\.(jpe?g|png|gif|webp|tiff?)$/i', '', $title);
        return trim(str_replace('_', ' ', $title));
    }

    /**
     * Pexels. Free key. The licence allows commercial use and requires no
     * attribution, which is why the credit line says so plainly rather than
     * leaving a caption that implies an obligation that does not exist.
     */
    private static function pexels(string $query, int $per_page, string $orientation): array
    {
        $key = self::key('pexels_api_key');
        if ($key === '') {
            return ['success' => false, 'error' => 'No Pexels key configured.'];
        }

        $args = ['query' => $query, 'per_page' => $per_page];
        $map  = ['tall' => 'portrait', 'wide' => 'landscape', 'square' => 'square'];
        if (isset($map[$orientation])) {
            $args['orientation'] = $map[$orientation];
        }

        $got = self::get(
            'https://api.pexels.com/v1/search?' . http_build_query($args),
            ['Authorization' => $key]
        );
        if (!$got['ok']) {
            return ['success' => false, 'error' => $got['error']];
        }
        $body = $got['body'];

        $out = [];
        foreach ((array) ($body['photos'] ?? []) as $p) {
            $src = (array) ($p['src'] ?? []);
            $out[] = [
                // Pexels photos have no title. `alt` is the description their
                // contributors write, which is the closest honest thing.
                'title'               => (string) ($p['alt'] ?? ''),
                'url'                 => (string) ($src['large2x'] ?? $src['large'] ?? $src['original'] ?? ''),
                'creator'             => (string) ($p['photographer'] ?? ''),
                'license'             => 'Pexels License (free commercial use, no attribution required)',
                'source'              => 'pexels',
                'foreign_landing_url' => (string) ($p['url'] ?? ''),
            ];
        }
        return ['success' => true, 'results' => $out];
    }

    /**
     * Pixabay. Free key.
     *
     * Two quirks that are theirs, not ours. per_page must be at least 3 — the
     * API returns HTTP 400 for 1 or 2 — so it is raised, which is why a caller
     * asking for one picture can get three. And the key goes in the QUERY
     * STRING, because that is the only way this API accepts it.
     */
    private static function pixabay(string $query, int $per_page, string $orientation): array
    {
        $key = self::key('pixabay_api_key');
        if ($key === '') {
            return ['success' => false, 'error' => 'No Pixabay key configured.'];
        }

        $args = [
            'key'        => $key,
            'q'          => $query,
            'per_page'   => max(3, $per_page),
            'image_type' => 'photo',
            'safesearch' => 'true',
        ];
        // Pixabay has horizontal and vertical and no square, so 'square' sends
        // no filter rather than a wrong one.
        $map = ['tall' => 'vertical', 'wide' => 'horizontal'];
        if (isset($map[$orientation])) {
            $args['orientation'] = $map[$orientation];
        }

        $got = self::get('https://pixabay.com/api/?' . http_build_query($args));
        if (!$got['ok']) {
            return ['success' => false, 'error' => $got['error']];
        }
        $body = $got['body'];

        $out = [];
        foreach ((array) ($body['hits'] ?? []) as $h) {
            $out[] = [
                // Pixabay has no title either, only tags. "desert, dune, sand"
                // reads acceptably as alt text and is at least true.
                'title'               => (string) ($h['tags'] ?? ''),
                'url'                 => (string) ($h['largeImageURL'] ?? $h['webformatURL'] ?? ''),
                'creator'             => (string) ($h['user'] ?? ''),
                'license'             => 'Pixabay Content License (free commercial use, no attribution required)',
                'source'              => 'pixabay',
                'foreign_landing_url' => (string) ($h['pageURL'] ?? ''),
            ];
        }
        return ['success' => true, 'results' => $out];
    }

    // ---- one HTTP path for all four ---------------------------------------

    /**
     * GET and decode JSON into an explicit envelope: ['ok' => true, 'body' =>
     * array] or ['ok' => false, 'error' => string].
     *
     * The envelope exists because a decoded body can legitimately CONTAIN a key
     * called 'error' — MediaWiki reports a bad parameter that way, with HTTP
     * 200 — so "did the fetch work" and "what did it say" cannot share one
     * array without one answering for the other.
     *
     * The status code is checked, which the single-source version of this code
     * did not do. That mattered the moment a fallback existed: Openverse
     * answers HTTP 429 when its daily allowance is gone, and a 429 body decodes
     * to a perfectly valid array with no results in it. Treated as "no
     * pictures" it would look like the search simply found nothing. Treated as
     * an error, the caller moves to the next source — which is the whole point.
     *
     * @param array<string,string> $headers
     * @return array{ok:bool,body?:array<string,mixed>,error?:string}
     */
    private static function get(string $url, array $headers = []): array
    {
        $headers['User-Agent'] = 'Keelhob/' . KEELHOB_VERSION . ' (+https://keelhob.com)';

        $resp = wp_remote_get($url, ['timeout' => 20, 'headers' => $headers]);
        if (is_wp_error($resp)) {
            return ['ok' => false, 'error' => $resp->get_error_message()];
        }

        $code = (int) wp_remote_retrieve_response_code($resp);
        if ($code === 429) {
            return ['ok' => false, 'error' => 'Rate limit reached (HTTP 429).'];
        }
        if ($code < 200 || $code >= 300) {
            return ['ok' => false, 'error' => 'HTTP ' . $code . '.'];
        }

        $body = json_decode(wp_remote_retrieve_body($resp), true);
        if (!is_array($body)) {
            return ['ok' => false, 'error' => 'Malformed response.'];
        }

        // MediaWiki answers a bad request with HTTP 200 and an error object.
        if (isset($body['error'])) {
            $why = is_array($body['error'])
                ? (string) ($body['error']['info'] ?? $body['error']['code'] ?? 'unknown')
                : (string) $body['error'];
            return ['ok' => false, 'error' => 'API error: ' . $why];
        }

        return ['ok' => true, 'body' => $body];
    }
}
