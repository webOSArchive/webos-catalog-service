<?php
/**
 * reviews.php — community ratings & reviews, written from signed-in devices.
 *
 * Dispatch follows storage.php: ?m=<method>, JSON body on POST. Reads are GET,
 * writes are POST. Reading everyone's reviews stays on getMuseumReviews.php.
 *
 *   GET  ?m=getMyReview     &app_id=<numeric>   -> {reviewed, review|null, postShutdown, names:{full, initial}}
 *   POST ?m=submitReview    {app_id, score(1-5), comment?, nameStyle?, locale?}
 *   POST ?m=deleteMyReview  {app_id}
 *
 * nameStyle: "full" (default) | "initial" | "anonymous". The published name comes
 * from the account's display name, never from the request.
 *
 * Auth on every call: "Authorization: PalmAuth token=<token>" (like storage.php),
 * resolved by AccountRepository::verifyDeviceToken(). 401 otherwise. There is no
 * install gate: any signed-in account can rate any app.
 *
 * submitReview rejects comments that fail the profanity filter (422
 * "inappropriate_language"); nothing is stored. The filter lives here, server
 * side, because a client-side check is trivially bypassed.
 */

require_once __DIR__ . '/ratelimit.php';
require_once __DIR__ . '/../includes/AccountRepository.php';
require_once __DIR__ . '/../includes/ReviewRepository.php';
require_once __DIR__ . '/../includes/ProfanityFilter.php';

// No CORS headers: the only client is the on-device app (not a browser), and nginx
// already adds a global Access-Control-Allow-Origin (a second one would break browsers).
header('Content-Type: application/json');
checkRateLimit(600, 3600);

$method = $_GET['m'] ?? '';
$body   = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) {
    $body = [];
}

function reviews_fail($status, $error, $message) {
    http_response_code($status);
    echo json_encode(['error' => $error, 'message' => $message]);
    exit;
}

function reviews_require_verb($verb) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $verb) {
        reviews_fail(405, 'method_not_allowed', "This method requires $verb");
    }
}

function reviews_token($body) {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if ($auth !== '' && preg_match('/token=([A-Za-z0-9]+)/', $auth, $m)) {
        return $m[1];
    }
    if (!empty($_GET['token'])) {
        return (string)$_GET['token'];
    }
    if (!empty($body['token'])) {
        return (string)$body['token'];
    }
    return null;
}

function reviews_shape($row) {
    if (!$row) {
        return null;
    }
    return [
        'id'          => (int)$row['id'],
        'score'       => (int)$row['score'],
        'comment'     => (string)($row['comments'] ?? ''),
        'creator'     => (string)($row['creator'] ?? ''),
        'isAnonymous' => (bool)$row['is_anonymous'],
        'created'     => $row['created'] ? str_replace(' ', 'T', $row['created']) . 'Z' : null,
    ];
}

// -- Authenticate ------------------------------------------------------------

$token = reviews_token($body);
if ($token === null) {
    reviews_fail(401, 'unauthorized', 'Missing account token');
}
$accounts = new AccountRepository();
$account  = $accounts->verifyDeviceToken($token);
if (!$account) {
    reviews_fail(401, 'unauthorized', 'Invalid or expired account token');
}
$accountId = (int)$account['id'];
$deviceId  = isset($_SERVER['HTTP_X_PALM_DEVICE_ID'])
    ? substr((string)$_SERVER['HTTP_X_PALM_DEVICE_ID'], 0, 128)
    : $accounts->deviceIdForToken($token);   // the device the token was issued to

$config = [];
$configPath = __DIR__ . '/config.php';
if (file_exists($configPath)) {
    $config = include($configPath);
}

$appIdRaw = $_GET['app_id'] ?? ($body['app_id'] ?? '');
if (!is_scalar($appIdRaw) || !preg_match('/^[0-9]{1,10}$/', (string)$appIdRaw)) {
    reviews_fail(400, 'invalid_app_id', 'app_id must be the numeric catalog app id');
}
$appId = (int)$appIdRaw;

$repo = new ReviewRepository();
$app  = $repo->findApp($appId);
if (!$app) {
    reviews_fail(404, 'not_found', 'No such app');
}

/** Per-account write throttle; the per-IP limit alone is shared behind Cloudflare. */
function reviews_check_write_limit($accountId, $config) {
    $limit = $config['review_writes_per_hour'] ?? 30;
    if ((new RateLimit())->isRateLimited('review.acct.' . $accountId, $limit, 3600)) {
        reviews_fail(429, 'rate_limited', 'Too many review changes. Please try again later.');
    }
}

// -- Methods -----------------------------------------------------------------

switch ($method) {
    case 'getMyReview':
        reviews_require_verb('GET');
        $row = $repo->getByAccount($appId, $accountId);
        echo json_encode([
            'reviewed'     => $row !== null,
            'review'       => reviews_shape($row),
            'postShutdown' => (bool)$app['post_shutdown'],
            // The names the account would publish under, so the client needs no
            // second call (device.php is behind a tighter nginx rate limit).
            'names'        => [
                'full'    => ReviewRepository::creatorName($account, 'full'),
                'initial' => ReviewRepository::creatorName($account, 'initial'),
            ],
        ]);
        break;

    case 'submitReview':
        reviews_require_verb('POST');
        reviews_check_write_limit($accountId, $config);

        $score = $body['score'] ?? null;
        if (!is_numeric($score) || (int)$score != $score || $score < 1 || $score > 5) {
            reviews_fail(400, 'invalid_score', 'score must be a whole number from 1 to 5');
        }
        $comment = $body['comment'] ?? '';
        if (!is_string($comment)) {
            reviews_fail(400, 'invalid_comment', 'comment must be text');
        }
        $comment = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $comment));
        if (mb_strlen($comment) > ReviewRepository::MAX_COMMENT_CHARS) {
            reviews_fail(400, 'comment_too_long', 'Reviews are limited to ' . ReviewRepository::MAX_COMMENT_CHARS . ' characters');
        }

        $filter = new ProfanityFilter();
        $hit = $filter->firstMatch($comment);
        if ($hit !== null) {
            error_log(sprintf('reviews.php: rejected review, profanity "%s" (account %d, device %s, app %d)',
                $hit, $accountId, $deviceId ?? '-', $appId));
            reviews_fail(422, 'inappropriate_language', 'Please remove inappropriate language and try again.');
        }

        $nameStyle = $body['nameStyle'] ?? 'full';
        if (!in_array($nameStyle, ['full', 'initial', 'anonymous'], true)) {
            $nameStyle = 'full';
        }
        $locale = isset($body['locale']) && is_string($body['locale']) && preg_match('/^[a-z]{2}_[A-Za-z]{2}$/', $body['locale'])
            ? $body['locale'] : 'en_US';

        $row = $repo->submit($appId, $account, (int)$score, $comment !== '' ? $comment : null, $nameStyle, $deviceId, $locale);
        echo json_encode(['reviewed' => true, 'review' => reviews_shape($row)]);
        break;

    case 'deleteMyReview':
        reviews_require_verb('POST');
        reviews_check_write_limit($accountId, $config);
        echo json_encode(['deleted' => $repo->deleteByAccount($appId, $accountId)]);
        break;

    default:
        reviews_fail(400, 'unknown_method', 'Unknown method');
}
