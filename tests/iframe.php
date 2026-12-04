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

function captchaRequest($post = [], $get = [], $enabled = true) {
    Crypto::$nextGuids = [makeGuid(), makeGuid()];
    return request(['type' => 'math', 'minValue' => 3, 'maxValue' => 3], $post, $get, [], ['allow-iframe-embedding' => $enabled]);
}

function makeGuid() {
    $hex = bin2hex(random_bytes(16));
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split($hex, 4));
}

function statelessRequest($post = [], $get = [], $enabled = true) {
    $_SESSION = $_COOKIE = [];
    return captchaRequest($post, $get, $enabled);
}

function formInputs($script) {
    $values = [];
    foreach ([Module::CLIENT_KEY, Module::FRAME_PROOF] as $name) {
        $pattern = '/name: "' . preg_quote($name, '/') . '"\}\)\.val\("([0-9a-f-]+)"\)/';
        check(preg_match($pattern, $script, $match) === 1, "Missing form input $name");
        $values[$name] = $match[1];
    }
    check(str_contains($script, 'if (window.self !== window.top)'), 'Frame proof input is missing a frame check');
    return $values;
}

$_SERVER['HTTPS'] = 'on';
unset($_SERVER['HTTP_SEC_FETCH_DEST']);
Project::$headers = ['normal' => 'Second page'];

$module = statelessRequest();
$form = formInputs(implode(' ', property($module, 'scripts_delayed')));
$key = Module::STORE_KEY . 'public-hash_' . $form[Module::CLIENT_KEY];
$row = SurveyFramework::$logs[$key];
check($row['frame_digest'] === hash('sha256', $form[Module::FRAME_PROOF]) && !$row['passed'], 'Frame binding missing');
check(!in_array($form[Module::FRAME_PROOF], $row, true), 'Frame secret was stored in the module log');
check((string)$row['expected'] === '6', 'Fixed math fixture did not produce 3 + 3');
$answer = ['captcha' => '6'];

foreach ([null, [], str_repeat('0', 64)] as $missingOrWrong) {
    $module = statelessRequest([Module::FRAME_PROOF => $missingOrWrong] + $form + $answer);
    check(!isset($GLOBALS['Proj']->metadata['normal']) && $_POST === [], 'Lost proof must leave the survey closed');
    check(str_contains(implode(' ', property($module, 'scripts_regular')), 'Open survey in a new tab'), 'Missing fallback link');
    check(SurveyFramework::$logs[$key] === $row, 'Changed another form’s challenge');
}
statelessRequest($form + $answer, ['s' => 'second-arm']);
check(!isset($GLOBALS['Proj']->metadata['normal']), 'Wrong arm accepted proof');
statelessRequest($form + $answer, [], false);
check(!isset($GLOBALS['Proj']->metadata['normal']), 'Disabled project accepted proof');

$originalIssue = SurveyFramework::$logs[$key]['frame_issued'] = time() - 150;
$module = statelessRequest($form + ['captcha' => '-1234']);
check(!isset($GLOBALS['Proj']->metadata['normal']) && !SurveyFramework::$logs[$key]['passed'], 'Incorrect answer unlocked the survey');
check(SurveyFramework::$logs[$key]['frame_issued'] === $originalIssue, 'Wrong answer extended expiry');
$form = formInputs(implode(' ', property($module, 'scripts_delayed')));
$module = statelessRequest($form + ['captcha' => (string)SurveyFramework::$logs[$key]['expected']]);
check(isset($GLOBALS['Proj']->metadata['normal']) && SurveyFramework::$logs[$key]['passed'] && $_POST === [], 'Correct answer did not unlock the survey');
$solvedScript = implode(' ', property($module, 'scripts_regular'));
check(!str_contains($solvedScript, 'Open survey in a new tab'), 'Pagination alone produced a standalone link');
$solved = formInputs($solvedScript);
check($solved[Module::CLIENT_KEY] === $form[Module::CLIENT_KEY] && $solved[Module::FRAME_PROOF] !== $form[Module::FRAME_PROOF], 'Solving did not rotate the form secret');
check(SurveyFramework::$logs[$key]['frame_issued'] === $originalIssue, 'Correct answer extended expiry');

$submission = ['submit-action' => 'submit-btn-saverecord', 'normal' => 'test answer'];
statelessRequest($form + $submission);
check($_POST === [] && !isset($GLOBALS['Proj']->metadata['normal']), 'Pre-solve proof authorized the first submission');
$module = statelessRequest($solved + $submission);
check($_POST === $submission && isset($GLOBALS['Proj']->metadata['normal']), 'Verified submission lost values or forwarded proof');
ob_start();
$module->redcap_survey_page(355, null, 'form_1', 1, null, 'public-hash', null);
check(formInputs(ob_get_clean()) === $solved, 'Validation redisplay lost proof');
$module->redcap_save_record(355, 'fixture', 'form_1', 1, null, 'public-hash', 20, 1);
check(!isset(SurveyFramework::$logs[$key]), 'Save did not consume proof');
statelessRequest($solved + $submission);
check($_POST === [] && !isset($GLOBALS['Proj']->metadata['normal']), 'Consumed proof was reused');
SurveyFramework::$logs[$key] = [
    'frame_digest' => hash('sha256', $solved[Module::FRAME_PROOF]),
    'frame_issued' => time() - 7201,
    'passed' => true,
];
statelessRequest($solved + $submission);
check($_POST === [] && !isset($GLOBALS['Proj']->metadata['normal']), 'Expired proof was accepted');

Project::$headers = [];

// A standalone form uses the native session even with the project option enabled.
$module = statelessRequest();
$form = formInputs(implode(' ', property($module, 'scripts_delayed')));
$key = Module::STORE_KEY . 'public-hash_' . $form[Module::CLIENT_KEY];
$module = captchaRequest([Module::CLIENT_KEY => $form[Module::CLIENT_KEY], 'captcha' => (string)SurveyFramework::$logs[$key]['expected']]);
check(isset($GLOBALS['Proj']->metadata['normal']), 'Native session failed on an iframe-enabled project');

SurveyFramework::$logs = [];
statelessRequest([], ['s' => 'private-hash']);
check(SurveyFramework::$logs === [], 'Private survey issued a challenge');
$module = statelessRequest([], [], false);
check(!isset(current(SurveyFramework::$logs)['frame_digest']) && !str_contains(implode(' ', property($module, 'scripts_delayed')), Module::FRAME_PROOF), 'Disabled project issued proof');
SurveyFramework::$logs = [];
$_SERVER['HTTPS'] = 'off';
statelessRequest();
check(!isset(current(SurveyFramework::$logs)['frame_digest']), 'HTTP survey issued a frame proof');

echo "Cookie-free iframe verification, proof rotation, expiry and save regressions passed.\n";
