<?php
require_once __DIR__ . '/survey-bootstrap.php';
use DE\RUB\SEG\NEDCaptcha2ExternalModule\NEDCaptcha2ExternalModule as Module;

// Model the primary DB reads used for a proof shared by different native sessions.
function db_query($sql, $args, $connection, $mode, $primary) {
    check($primary === true, 'Embedded proof read or lock used a replica');
    if (str_starts_with($sql, 'SELECT GET_LOCK')) {
        $GLOBALS['proofLock'] = $args[0];
        return new SurveyResult(['acquired' => '1']);
    }
    if (str_starts_with($sql, 'SELECT RELEASE_LOCK')) return new SurveyResult([]);
    [$projectId, $storeKey] = $args;
    check($GLOBALS['proofLock'] === hash('sha256', "nedcaptcha2:$projectId:$storeKey"), 'Read before locking the challenge');
    check($projectId === 355 && str_contains($sql, 'project_id = ? AND message = ?'), 'Missing project scope');
    return new SurveyResult(SurveyFramework::$logs[$storeKey] ?? null);
}

class RCView {
    public static function script($script, $delayed = false) { return $script; }
}

function embeddedRequest($post = [], $get = []) {
    $_SESSION = [];
    return request(['type' => 'custom', 'custom' => [['challenge' => 'Test', 'response' => 'answer']]], $post, $get);
}
$_SERVER['HTTPS'] = 'on';
$_SERVER['HTTP_SEC_FETCH_DEST'] = 'iframe';
embeddedRequest();
$key = array_key_first(SurveyFramework::$logs);
$prefix = Module::STORE_KEY . 'public-hash_';
$client = substr($key, strlen($prefix));
check(preg_match('/^f-[0-9a-f]{32}$/D', $client), 'Frame challenge missing');
$row = SurveyFramework::$logs[$key];
check(isset($row['frame_owner'], $row['frame_issued']) && !$row['passed'], 'Frame binding missing');
// CLI does not expose response headers. Substitute a known digest for the HTTP cookie round trip.
$cookie = '__Host-nedcaptcha2-' . $client;
$secret = bin2hex(random_bytes(32));
SurveyFramework::$logs[$key]['frame_owner'] = hash('sha256', $secret);
$proof = [Module::CLIENT_KEY => $client];
$answer = $proof + ['captcha' => 'answer'];

foreach ([null, [], str_repeat('0', 64)] as $missingOrWrong) {
    $_COOKIE = [$cookie => $missingOrWrong];
    $module = embeddedRequest($answer);
    check(!isset($GLOBALS['Proj']->metadata['normal']) && $_POST === [], 'Lost ownership must leave the survey closed');
    check(str_contains(implode(' ', property($module, 'scripts_regular')), 'Open survey in a new tab'), 'Missing fallback link');
    check(!SurveyFramework::$logs[$key]['passed'], 'Changed another browser’s proof');
}
$_COOKIE = [$cookie => $secret];
embeddedRequest($answer, ['s' => 'second-arm']);
check(!isset($GLOBALS['Proj']->metadata['normal']), 'Wrong arm accepted proof');
$originalIssue = SurveyFramework::$logs[$key]['frame_issued'] = time() - 150;
embeddedRequest($proof + ['captcha' => 'incorrect']);
check(!SurveyFramework::$logs[$key]['passed'] && SurveyFramework::$logs[$key]['frame_issued'] === $originalIssue, 'Failed answer changed ownership or extended expiry');
embeddedRequest($answer);
check(isset($GLOBALS['Proj']->metadata['normal']) && SurveyFramework::$logs[$key]['passed'] && $_POST === [], 'Correct answer did not unlock the survey');
$post = $proof + ['submit-action' => 'submit-btn-saverecord', 'normal' => 'test answer'];
$module = embeddedRequest($post);
check($_POST === array_diff_key($post, $proof), 'Verified first submission lost survey values or forwarded the module proof');
ob_start();
$module->redcap_survey_page(355, null, 'form_1', 1, null, 'public-hash', null);
check(str_contains(ob_get_clean(), $client), 'Validation redisplay lost proof');
$module->redcap_save_record(355, 'fixture', 'form_1', 1, null, 'public-hash', 20, 1);
check(!isset(SurveyFramework::$logs[$key]), 'Save did not consume proof');
embeddedRequest($post);
check($_POST === [] && !isset($GLOBALS['Proj']->metadata['normal']), 'Consumed proof was reused');
SurveyFramework::$logs[$key] = ['frame_owner' => hash('sha256', $secret), 'frame_issued' => time() - 7201, 'passed' => true];
embeddedRequest($post);
check($_POST === [] && !isset($GLOBALS['Proj']->metadata['normal']), 'Expired proof was accepted');
// A still-active REDCap session remains sufficient when the module cookie is blocked.
$_COOKIE = [];
SurveyFramework::$logs = [];
$params = ['type' => 'custom', 'custom' => [['challenge' => 'Test', 'response' => 'answer']]];
embeddedRequest();
$key = array_key_first(SurveyFramework::$logs);
$client = substr($key, strlen($prefix));
request($params, [Module::CLIENT_KEY => $client, 'captcha' => 'answer']);
check(isset($GLOBALS['Proj']->metadata['normal']), 'Native session fallback failed');

// Private surveys and projects with CAPTCHA disabled must never issue an iframe cookie.
SurveyFramework::$logs = [];
embeddedRequest([], ['s' => 'private-hash']);
request(['type' => 'none']);
check(SurveyFramework::$logs === [], 'Inactive or private survey issued a challenge');
$_SERVER['HTTP_SEC_FETCH_DEST'] = 'document';
embeddedRequest();
check(!isset(current(SurveyFramework::$logs)['frame_owner']), 'Standalone survey issued a frame challenge');
echo "Embedded CAPTCHA ownership, expiry, fallback and save regressions passed.\n";
