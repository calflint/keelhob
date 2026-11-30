<?php
/**
 * image_search — the request that goes out, and the attribution that comes back.
 *
 * This is the tool an agent reaches for most on a real build: it is what finds
 * a usable photo when the owner has configured no image-generation key at all.
 * It touches no database. It builds a query string, makes one HTTP call, and
 * maps the reply. Every one of those three steps is a place where a silent
 * change costs somebody something real, so each is asserted here directly.
 *
 * Two of the assertions below are not about correctness in the ordinary sense.
 *
 * The `page_size` clamp is a limit on what this plugin will ask a free public
 * API for. Openverse charges nobody and rate-limits politely, and a tool that
 * can be handed `per_page => 5000` by a confused model is a tool that abuses
 * that. `min(20, ...)` is the whole defence and nothing proved it worked.
 *
 * The `license` join is a licensing obligation, not a display detail. Openverse
 * returns the licence and its version in two fields; an image used under
 * `cc-by` must be attributed with the version, and a broken join here produces
 * a plausible-looking string that does not satisfy the licence. The test asks
 * for the exact string.
 *
 * `attach_to` / `set_featured` are deliberately not tested here. That path
 * calls sideload(), which needs a real media library, and the live smoke test
 * covers it against an actual install instead.
 */

KH_Test::group('image_search — the outgoing request');

// 1. No query means no call. Not an empty result, not a call with q= blank:
//    nothing leaves the site. kh_test_http_last records every request the
//    stubs see, so clearing it first makes its absence the assertion.
kh_test_reset_ajax();
unset($GLOBALS['kh_test_http_last']);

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
kh_test_reset_ajax();
kh_test_http_queue(200, ['results' => [['title' => 'A', 'url' => 'https://example.test/a.jpg']]]);
Keelhob_Tools_Ops::image_search(['query' => 'desert dunes', 'per_page' => 99]);
KH_Test::contains(
    'page_size=20',
    $GLOBALS['kh_test_http_last']['url'],
    'per_page=99 is clamped to page_size=20 in the URL that actually went out'
);

// A sane number is passed through untouched, so the clamp is a ceiling and not
// a hard-coded value pretending to be one.
kh_test_reset_ajax();
kh_test_http_queue(200, ['results' => [['title' => 'A', 'url' => 'https://example.test/a.jpg']]]);
Keelhob_Tools_Ops::image_search(['query' => 'desert dunes', 'per_page' => 3]);
KH_Test::contains(
    'page_size=3',
    $GLOBALS['kh_test_http_last']['url'],
    'per_page=3 is passed through — the clamp is a ceiling, not a fixed size'
);

// 3. orientation becomes aspect_ratio. The names differ on purpose: ours reads
//    the way a person asks for it, Openverse's is the API's. A rename on either
//    side stops filtering silently, and a wrong-shaped image is the kind of bug
//    that reaches a published page before anyone notices.
kh_test_reset_ajax();
kh_test_http_queue(200, ['results' => [['title' => 'A', 'url' => 'https://example.test/a.jpg']]]);
Keelhob_Tools_Ops::image_search(['query' => 'desert dunes', 'orientation' => 'square']);
KH_Test::contains(
    'aspect_ratio=square',
    $GLOBALS['kh_test_http_last']['url'],
    'orientation is sent as aspect_ratio, the name Openverse answers to'
);

// Omitting it must omit the parameter entirely rather than send an empty one,
// which Openverse reads as a filter that matches nothing.
kh_test_reset_ajax();
kh_test_http_queue(200, ['results' => [['title' => 'A', 'url' => 'https://example.test/a.jpg']]]);
Keelhob_Tools_Ops::image_search(['query' => 'desert dunes']);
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
KH_Test::contains(
    'license_type=all',
    $GLOBALS['kh_test_http_last']['url'],
    'license_type=all is requested, which is what keeps the results reusable'
);
KH_Test::same(
    'Keelhob/' . KEELHOB_VERSION,
    $GLOBALS['kh_test_http_last']['args']['headers']['User-Agent'],
    'the request identifies itself as Keelhob and its version, as a good API citizen'
);

KH_Test::group('image_search — the reply that comes back');

// 4. The licence and its version arrive in two fields and must be returned as
//    one attribution string. This is the licensing assertion.
kh_test_reset_ajax();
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

// A licence with no version must not come back with a trailing space, because
// that string is printed into a caption exactly as it is.
kh_test_reset_ajax();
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
kh_test_reset_ajax();
kh_test_http_queue(200, ['results' => [['url' => 'https://example.test/bare.jpg']]]);
$out = Keelhob_Tools_Ops::image_search(['query' => 'dune']);
KH_Test::same('', $out['results'][0]['title'], 'a missing title becomes an empty string, not a warning');
KH_Test::same('', $out['results'][0]['creator'], 'a missing creator becomes an empty string');
KH_Test::same('', $out['results'][0]['license'], 'a missing licence becomes an empty string');

// 5. No images is a failure, not an empty success. An agent that is handed
//    success with nothing in it will carry on and publish a post with no image.
kh_test_reset_ajax();
kh_test_http_queue(200, ['results' => []]);
$out = Keelhob_Tools_Ops::image_search(['query' => 'nothing matches this']);
KH_Test::same(
    ['success' => false, 'error' => 'No images found for that query.'],
    $out,
    'an empty result set fails, so the caller cannot publish an imageless post thinking it worked'
);

// A reply with no results key at all behaves the same way, rather than fatalling
// on an undefined index.
kh_test_reset_ajax();
kh_test_http_queue(200, ['detail' => 'something else entirely']);
$out = Keelhob_Tools_Ops::image_search(['query' => 'dune']);
KH_Test::ok($out['success'] === false, 'a reply with no results key fails cleanly rather than fatalling');

// A transport failure is reported with the message WordPress gave, not
// swallowed into "no images found" — the two need different fixes.
kh_test_reset_ajax();
$GLOBALS['kh_test_http'] = [new WP_Error('http_request_failed', 'cURL error 28: timed out')];
$out = Keelhob_Tools_Ops::image_search(['query' => 'dune']);
KH_Test::same(
    ['success' => false, 'error' => 'cURL error 28: timed out'],
    $out,
    'a network failure returns its own message, not "no images found"'
);

kh_test_reset_ajax();
