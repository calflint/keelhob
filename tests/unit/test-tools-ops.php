<?php
/**
 * image_search — what goes out, what comes back, and what happens when a
 * library says no.
 *
 * This is the tool an agent reaches for most on a real build: it is what finds
 * a usable photo when the owner has configured no image-generation key at all.
 * It touches no database. It builds a query string, makes one HTTP call, and
 * maps the reply. Every one of those three steps is a place where a silent
 * change costs somebody something real, so each is asserted here directly.
 *
 * Several of the assertions below are not about correctness in the ordinary
 * sense.
 *
 * The `page_size` clamp is a limit on what this plugin will ask a free public
 * API for. Openverse charges nobody and rate-limits politely, and a tool that
 * can be handed `per_page => 5000` by a confused model is a tool that abuses
 * that. `min(20, ...)` is the whole defence and nothing proved it worked.
 *
 * The `license` strings are a licensing obligation, not a display detail. Two
 * of the four sources return the licence in two fields that must be joined, and
 * two return a licence that requires no credit line at all. A caption is
 * printed from that string exactly as it is, so each one is asserted literally.
 *
 * The fall-through is the newest and least obvious part. Openverse allows 1000
 * anonymous searches a DAY for a whole site — it says so in its own
 * x-ratelimit-limit-anon_sustained header — and before there was a second
 * source the 1001st call simply failed mid-build. The tests under "falling
 * through" are the ones that prove an exhausted library is survivable.
 *
 * `attach_to` / `set_featured` are deliberately not tested here. That path
 * calls sideload(), which needs a real media library, and the live smoke test
 * covers it against an actual install instead.
 */

/** Forget any key an earlier test configured, and empty the HTTP queue. */
function kh_test_images_reset(): void
{
    kh_test_reset_ajax();
    Keelhob::instance()->update(['pexels_api_key' => '', 'pixabay_api_key' => '']);
    unset($GLOBALS['kh_test_http_last']);
}

/** One Openverse-shaped result, for tests that only care about the request. */
function kh_test_openverse_body(): array
{
    return ['results' => [['title' => 'A', 'url' => 'https://example.test/a.jpg']]];
}

KH_Test::group('image_search — the outgoing request');

// 1. No query means no call. Not an empty result, not a call with q= blank:
//    nothing leaves the site. kh_test_http_last records every request the
//    stubs see, so clearing it first makes its absence the assertion.
kh_test_images_reset();

$out = Keelhob_Tools_Ops::image_search([]);
KH_Test::same(
    ['success' => false, 'error' => 'query required.'],
    $out,
    'an empty query is refused with the exact error the schema promises'
);
KH_Test::ok(
    !isset($GLOBALS['kh_test_http_last']),
    'and no HTTP request was made at all — the refusal happens before the network'
);

// 2. per_page is clamped to 20, whatever is asked for. This is the line that
//    keeps a runaway model from hammering a free public API.
kh_test_images_reset();
kh_test_http_queue(200, kh_test_openverse_body());
Keelhob_Tools_Ops::image_search(['query' => 'desert dunes', 'per_page' => 99, 'source' => 'openverse']);
KH_Test::contains(
    'page_size=20',
    $GLOBALS['kh_test_http_last']['url'],
    'per_page=99 is clamped to page_size=20 in the URL that actually went out'
);

// A sane number is passed through untouched, so the clamp is a ceiling and not
// a hard-coded value pretending to be one.
kh_test_images_reset();
kh_test_http_queue(200, kh_test_openverse_body());
Keelhob_Tools_Ops::image_search(['query' => 'desert dunes', 'per_page' => 3, 'source' => 'openverse']);
KH_Test::contains(
    'page_size=3',
    $GLOBALS['kh_test_http_last']['url'],
    'per_page=3 is passed through — the clamp is a ceiling, not a fixed size'
);

// 3. orientation becomes aspect_ratio. The names differ on purpose: ours reads
//    the way a person asks for it, Openverse's is the API's. A rename on either
//    side stops filtering silently, and a wrong-shaped image is the kind of bug
//    that reaches a published page before anyone notices.
kh_test_images_reset();
kh_test_http_queue(200, kh_test_openverse_body());
Keelhob_Tools_Ops::image_search(['query' => 'desert dunes', 'orientation' => 'square', 'source' => 'openverse']);
KH_Test::contains(
    'aspect_ratio=square',
    $GLOBALS['kh_test_http_last']['url'],
    'orientation is sent as aspect_ratio, the name Openverse answers to'
);

// Omitting it must omit the parameter entirely rather than send an empty one,
// which Openverse reads as a filter that matches nothing.
kh_test_images_reset();
kh_test_http_queue(200, kh_test_openverse_body());
Keelhob_Tools_Ops::image_search(['query' => 'desert dunes', 'source' => 'openverse']);
KH_Test::ok(
    strpos($GLOBALS['kh_test_http_last']['url'], 'aspect_ratio') === false,
    'no orientation means no aspect_ratio parameter, not an empty one'
);

// The two fixed arguments. mature=false is a content decision on behalf of
// every site that installs this, and license_type=all is what makes the results
// usable at all. Neither should ever quietly flip.
KH_Test::contains(
    'mature=false',
    $GLOBALS['kh_test_http_last']['url'],
    'mature content is excluded on every request'
);
// This is the assertion that keeps a site out of trouble. license_type=all
// includes NonCommercial and NoDerivatives work, and a live check against the
// real API returned a by-nc-nd photo as the FIRST result for "desert dune
// sunrise" -- unusable on a business site, and unusable cropped. Only work
// that may be used commercially AND altered is asked for.
KH_Test::contains(
    'license_type=commercial%2Cmodification',
    $GLOBALS['kh_test_http_last']['url'],
    'only commercially-usable, modifiable work is requested — never NonCommercial or NoDerivatives'
);
KH_Test::ok(
    strpos($GLOBALS['kh_test_http_last']['url'], 'license_type=all') === false,
    'and never license_type=all, which hands a business site a photo it may not use'
);

// Wikimedia's own policy asks automated clients to identify themselves with a
// contact point. Four libraries now see this header, so it says who we are and
// where to complain — and nothing about the site making the request.
KH_Test::same(
    'Keelhob/' . KEELHOB_VERSION . ' (+https://keelhob.com)',
    $GLOBALS['kh_test_http_last']['args']['headers']['User-Agent'],
    'every request identifies itself as Keelhob, its version and a contact URL'
);

KH_Test::group('image_search — the reply that comes back');

// 4. The licence and its version arrive in two fields and must be returned as
//    one attribution string. This is the licensing assertion.
kh_test_images_reset();
kh_test_http_queue(200, ['results' => [[
    'title'               => 'Dune at dawn',
    'url'                 => 'https://example.test/dune.jpg',
    'creator'             => 'A. Photographer',
    'license'             => 'cc-by',
    'license_version'     => '4.0',
    'source'              => 'flickr',
    'foreign_landing_url' => 'https://example.test/page',
]]]);
$out = Keelhob_Tools_Ops::image_search(['query' => 'dune']);

KH_Test::ok($out['success'] === true, 'a result that has images returns success');
KH_Test::same('dune', $out['query'], 'the query is echoed back so a caller can log what it asked for');
KH_Test::same(1, count($out['results']), 'one result in, one result out');
KH_Test::same(
    'cc-by 4.0',
    $out['results'][0]['license'],
    'the licence and its version are joined into one attribution string'
);
KH_Test::same('Dune at dawn', $out['results'][0]['title'], 'the title is carried through');
KH_Test::same('A. Photographer', $out['results'][0]['creator'], 'the creator is carried through — attribution needs a name');
KH_Test::same(
    'https://example.test/page',
    $out['results'][0]['foreign_landing_url'],
    'the landing URL is carried through — attribution needs a link to the original'
);
KH_Test::same(null, $out['imported'], 'nothing is imported when attach_to was not asked for');

// Which library answered, and which were asked first. Unanswerable after the
// fact, and it is the first question an owner asks about a wrong-looking photo.
KH_Test::same('openverse', $out['source'], 'the reply names the source that answered');
KH_Test::same(['openverse'], $out['tried'], 'and lists what was tried, which on a hit is just the winner');
KH_Test::same(
    'openverse',
    $out['results'][0]['source'],
    'each result carries its own source, so a mixed list could never be ambiguous'
);

// A licence with no version must not come back with a trailing space, because
// that string is printed into a caption exactly as it is.
kh_test_images_reset();
kh_test_http_queue(200, ['results' => [[
    'title'   => 'Public domain dune',
    'url'     => 'https://example.test/pd.jpg',
    'license' => 'cc0',
]]]);
$out = Keelhob_Tools_Ops::image_search(['query' => 'dune']);
KH_Test::same(
    'cc0',
    $out['results'][0]['license'],
    'a licence with no version is returned clean, with no trailing space'
);

// Missing fields become empty strings rather than a PHP notice, because a
// third-party API is allowed to omit things.
kh_test_images_reset();
kh_test_http_queue(200, ['results' => [['url' => 'https://example.test/bare.jpg']]]);
$out = Keelhob_Tools_Ops::image_search(['query' => 'dune']);
KH_Test::same('', $out['results'][0]['title'], 'a missing title becomes an empty string, not a warning');
KH_Test::same('', $out['results'][0]['creator'], 'a missing creator becomes an empty string');
KH_Test::same('', $out['results'][0]['license'], 'a missing licence becomes an empty string');

// 5. No images anywhere is a failure, not an empty success. An agent that is
//    handed success with nothing in it will carry on and publish a post with
//    no image. Both free sources are asked before giving up.
kh_test_images_reset();
$out = Keelhob_Tools_Ops::image_search(['query' => 'nothing matches this']);
KH_Test::ok($out['success'] === false, 'an empty result set fails, so nobody publishes an imageless post thinking it worked');
KH_Test::same('No images found for that query.', $out['error'], 'with the plain reason');
KH_Test::same(
    ['openverse', 'wikimedia'],
    $out['tried'],
    'and both free sources were actually asked before giving up'
);

// A reply with no results key at all behaves the same way, rather than fatalling
// on an undefined index.
kh_test_images_reset();
kh_test_http_queue(200, ['detail' => 'something else entirely']);
$out = Keelhob_Tools_Ops::image_search(['query' => 'dune', 'source' => 'openverse']);
KH_Test::ok($out['success'] === false, 'a reply with no results key fails cleanly rather than fatalling');

KH_Test::group('image_search — falling through to another library');

// A transport failure against one source is recorded as ITS failure and the
// next source is asked. The note matters: "the network broke" and "nobody has
// a photo of that" need different fixes, and the old single-source version
// could only ever report one of them.
kh_test_images_reset();
$GLOBALS['kh_test_http'] = [new WP_Error('http_request_failed', 'cURL error 28: timed out')];
$out = Keelhob_Tools_Ops::image_search(['query' => 'dune']);
KH_Test::ok($out['success'] === false, 'both sources failing is still a failure');
KH_Test::same(
    'cURL error 28: timed out',
    $out['notes']['openverse'],
    'and the real network error is kept against the source it happened to'
);

// The rate limit is the reason this feature exists. Openverse answers HTTP 429
// when a site has spent its 1000 anonymous searches for the day, and a 429 body
// decodes to a valid array with no results in it — which read as "found
// nothing" would hide the problem completely. Here it falls through and
// Wikimedia Commons answers instead.
kh_test_images_reset();
kh_test_http_queue(429, ['detail' => 'Request was throttled.']);
kh_test_http_queue(200, ['query' => ['pages' => [[
    'title'     => 'File:Sossusvlei_dune_at_sunrise.jpg',
    'imageinfo' => [[
        'thumburl'       => 'https://example.test/thumb/1600px-dune.jpg',
        'url'            => 'https://example.test/original-80mb-dune.jpg',
        'descriptionurl' => 'https://commons.example.test/wiki/File:Dune.jpg',
        'extmetadata'    => [
            'LicenseShortName' => ['value' => 'CC BY-SA 4.0'],
            'Artist'           => ['value' => '<a href="//commons.example.test/wiki/User:Giles">Giles Laurent</a>'],
        ],
    ]],
]]]]);
$out = Keelhob_Tools_Ops::image_search(['query' => 'dune']);

KH_Test::ok($out['success'] === true, 'a rate-limited Openverse no longer means no picture');
KH_Test::same('wikimedia', $out['source'], 'Wikimedia Commons answered instead');
KH_Test::same(['openverse', 'wikimedia'], $out['tried'], 'and the reply says both were tried, in that order');

// The note has to name the rate limit. A 429 body decodes to a valid array
// with no results in it, so without the status check it would be recorded as
// "no results" — the picture would still arrive, and the owner would never
// learn that their daily allowance is gone. This assertion is what makes the
// status check load-bearing; a break test proved that removing it changed
// nothing at all before this line existed.
KH_Test::same(
    'Rate limit reached (HTTP 429).',
    $out['notes']['openverse'],
    'and the note says the allowance ran out, not "no results"'
);

// The Commons mapping, which is nothing like the Openverse one.
KH_Test::same(
    'Sossusvlei dune at sunrise',
    $out['results'][0]['title'],
    'the File: prefix, the .jpg and the underscores are stripped out of the title'
);
KH_Test::same(
    'https://example.test/thumb/1600px-dune.jpg',
    $out['results'][0]['url'],
    'the 1600px render is used, not the original — a Commons original can be 80MB'
);
KH_Test::same(
    'Giles Laurent',
    $out['results'][0]['creator'],
    'the artist arrives as HTML and is reduced to the name a caption needs'
);
KH_Test::same('CC BY-SA 4.0', $out['results'][0]['license'], 'the licence is read per file, because on Commons it varies per file');
KH_Test::same(
    'https://commons.example.test/wiki/File:Dune.jpg',
    $out['results'][0]['foreign_landing_url'],
    'and the file page is the attribution link'
);

// What Commons was actually asked for. filetype:bitmap keeps out SVG, PDF and
// video; namespace 6 is the File namespace. Either one missing turns an image
// search into a document search.
kh_test_images_reset();
kh_test_http_queue(200, ['query' => ['pages' => []]]);
Keelhob_Tools_Ops::image_search(['query' => 'dune', 'orientation' => 'tall', 'source' => 'wikimedia']);
$url = $GLOBALS['kh_test_http_last']['url'];
KH_Test::contains('filetype%3Abitmap', $url, 'Commons is asked for bitmaps only — no SVG, no PDF, no video');
KH_Test::contains('gsrnamespace=6', $url, 'and only inside the File namespace');
KH_Test::contains('iiurlwidth=1600', $url, 'asking for a 1600px render rather than the original');
KH_Test::contains('iiextmetadatafilter=LicenseShortName%7CArtist', $url, 'and for the two metadata fields attribution needs');
KH_Test::ok(
    strpos($url, 'orientation') === false && strpos($url, 'aspect_ratio') === false,
    'Commons has no orientation filter, so none is sent rather than a pretend one'
);

// MediaWiki reports a bad request with HTTP 200 and an error object, which is
// why "did the fetch work" cannot be read off the decoded body alone.
kh_test_images_reset();
kh_test_http_queue(200, ['error' => ['code' => 'badvalue', 'info' => 'Unrecognized value for parameter.']]);
$out = Keelhob_Tools_Ops::image_search(['query' => 'dune', 'source' => 'wikimedia']);
KH_Test::ok($out['success'] === false, 'a MediaWiki error object is a failure even though it arrives with HTTP 200');
KH_Test::contains(
    'Unrecognized value for parameter.',
    $out['notes']['wikimedia'],
    'and its own explanation is kept rather than replaced with "no results"'
);

KH_Test::group('image_search — the optional keyed libraries');

// With no key configured, neither keyed library is contacted at all. A request
// that cannot work must not be sent.
kh_test_images_reset();
KH_Test::same(
    ['openverse', 'wikimedia'],
    Keelhob_Image_Sources::order(),
    'with no keys configured, only the two free sources are in the running'
);

// Asking for one by name says what to do about it, and names the screen. The
// agent relays this string to the owner, who is the only one who can act on it.
kh_test_images_reset();
$out = Keelhob_Tools_Ops::image_search(['query' => 'dune', 'source' => 'pexels']);
KH_Test::ok($out['success'] === false, 'naming an unconfigured source fails rather than silently using another');
KH_Test::contains('WP Admin > Keelhob > Automation', $out['error'], 'and the error says exactly where the owner adds the key');
KH_Test::contains('pexels.com/api', $out['error'], 'and where to get one, free');
KH_Test::ok(!isset($GLOBALS['kh_test_http_last']), 'no request was sent for a source that has no key');

// A source that does not exist is refused with the list of ones that do,
// rather than quietly falling back and looking like it worked.
kh_test_images_reset();
$out = Keelhob_Tools_Ops::image_search(['query' => 'dune', 'source' => 'getty']);
KH_Test::ok($out['success'] === false, 'an unknown source is refused');
KH_Test::contains('openverse', $out['error'], 'and the error lists the sources that do exist');

// Once a key is set, that library goes FIRST. Better photographs are the only
// reason anybody configures one, so trying it after the free ones would make
// configuring it pointless.
kh_test_images_reset();
Keelhob::instance()->update(['pexels_api_key' => 'pexels-test-key']);
KH_Test::same(
    ['pexels', 'openverse', 'wikimedia'],
    Keelhob_Image_Sources::order(),
    'a configured Pexels key puts Pexels first, ahead of the free sources'
);

kh_test_http_queue(200, ['photos' => [[
    'alt'          => 'brown sand dune under blue sky',
    'photographer' => 'Jane Doe',
    'url'          => 'https://pexels.example.test/photo/123/',
    'src'          => [
        'large2x'  => 'https://pexels.example.test/large2x.jpg',
        'large'    => 'https://pexels.example.test/large.jpg',
        'original' => 'https://pexels.example.test/original.jpg',
    ],
]]]);
$out = Keelhob_Tools_Ops::image_search(['query' => 'dune', 'orientation' => 'tall']);

KH_Test::same('pexels', $out['source'], 'and Pexels is what answers');
KH_Test::same(['pexels'], $out['tried'], 'the free sources are never asked, because Pexels answered');
KH_Test::same(
    'brown sand dune under blue sky',
    $out['results'][0]['title'],
    'Pexels photos have no title, so the contributor-written alt text is used'
);
KH_Test::same('Jane Doe', $out['results'][0]['creator'], 'the photographer is carried through');
KH_Test::same(
    'https://pexels.example.test/large2x.jpg',
    $out['results'][0]['url'],
    'the large2x render is preferred over the full original'
);
KH_Test::same(
    'Pexels License (free commercial use, no attribution required)',
    $out['results'][0]['license'],
    'and the licence says plainly that no credit line is owed, rather than implying one is'
);

$url = $GLOBALS['kh_test_http_last']['url'];
KH_Test::contains('orientation=portrait', $url, 'tall is translated to portrait, which is the word Pexels uses');
KH_Test::same(
    'pexels-test-key',
    $GLOBALS['kh_test_http_last']['args']['headers']['Authorization'],
    'the key travels in the Authorization header, not in the URL'
);
KH_Test::ok(strpos($url, 'pexels-test-key') === false, 'and never in the query string, where it would land in access logs');

// Pixabay. Two quirks that are theirs: the key goes in the query string because
// that is the only way the API takes it, and per_page under 3 is an HTTP 400.
kh_test_images_reset();
Keelhob::instance()->update(['pixabay_api_key' => 'pixabay-test-key']);
KH_Test::same(
    ['pixabay', 'openverse', 'wikimedia'],
    Keelhob_Image_Sources::order(),
    'a configured Pixabay key puts Pixabay first'
);

kh_test_http_queue(200, ['hits' => [[
    'tags'          => 'desert, dune, sand',
    'user'          => 'SomeUser',
    'pageURL'       => 'https://pixabay.example.test/photos/dune-123/',
    'largeImageURL' => 'https://pixabay.example.test/large.jpg',
    'webformatURL'  => 'https://pixabay.example.test/640.jpg',
]]]);
$out = Keelhob_Tools_Ops::image_search(['query' => 'dune', 'per_page' => 1, 'orientation' => 'tall']);

KH_Test::same('pixabay', $out['source'], 'Pixabay answers when its key is the one configured');
KH_Test::same('desert, dune, sand', $out['results'][0]['title'], 'Pixabay has no titles either, so its tags become the description');
KH_Test::same('SomeUser', $out['results'][0]['creator'], 'the uploader is carried through');
KH_Test::same('https://pixabay.example.test/large.jpg', $out['results'][0]['url'], 'the large render is preferred over the 640px one');
KH_Test::same(
    'Pixabay Content License (free commercial use, no attribution required)',
    $out['results'][0]['license'],
    'and its licence is stated as plainly as Pexels\' is'
);

$url = $GLOBALS['kh_test_http_last']['url'];
KH_Test::contains('per_page=3', $url, 'per_page=1 is raised to 3, because Pixabay answers 1 and 2 with HTTP 400');
KH_Test::contains('orientation=vertical', $url, 'tall is translated to vertical, which is the word Pixabay uses');
KH_Test::contains('safesearch=true', $url, 'and safe search is on for every site that installs this');
KH_Test::contains('image_type=photo', $url, 'photos only — no clip art, no vectors');

// Pixabay has horizontal and vertical and no square, so square sends nothing
// rather than a filter that would quietly exclude everything.
kh_test_images_reset();
Keelhob::instance()->update(['pixabay_api_key' => 'pixabay-test-key']);
kh_test_http_queue(200, ['hits' => []]);
Keelhob_Tools_Ops::image_search(['query' => 'dune', 'orientation' => 'square', 'source' => 'pixabay']);
KH_Test::ok(
    strpos($GLOBALS['kh_test_http_last']['url'], 'orientation=') === false,
    'square sends no orientation to Pixabay, which has no such shape'
);

// And a keyed library that fails still falls through to the free ones, so a
// mistyped or expired key degrades to today's behaviour instead of breaking it.
kh_test_images_reset();
Keelhob::instance()->update(['pexels_api_key' => 'wrong-key']);
kh_test_http_queue(401, ['error' => 'Unauthorized']);
kh_test_http_queue(200, kh_test_openverse_body());
$out = Keelhob_Tools_Ops::image_search(['query' => 'dune']);
KH_Test::ok($out['success'] === true, 'a rejected key does not stop the search');
KH_Test::same('openverse', $out['source'], 'it falls through to the free sources');
KH_Test::same(['pexels', 'openverse'], $out['tried'], 'and the reply shows Pexels was tried first and did not answer');
KH_Test::contains('HTTP 401', $out['notes']['pexels'] ?? '', 'with the refusal recorded, so a bad key is diagnosable');

kh_test_images_reset();
