<?php namespace DE\RUB\SEG\NEDCaptcha2ExternalModule;

use ExternalModules\AbstractExternalModule;

class NEDCaptcha2ExternalModule extends AbstractExternalModule {
	
	const CLIENT_KEY = "__nedcaptcha2__ck__";
	const FRAME_PROOF = "__nedcaptcha2__frame_proof__";
	const STORE_KEY = "__nedcaptcha2__";
	const CHALLENGE_SESSION_KEY = '__nedcaptcha2_challenges__';
	const PENDING_SUBMISSION_SESSION_KEY = '__nedcaptcha2_pending_submissions__';
	const SESSION_COOKIE_PREFIX = "__nedcaptcha2session__";
	const SESSION_STORE_KEY = "__nedcaptcha2session__";

	const ANNOTATION_REPAIR_ERROR = 'The end of the @NEDCAPTCHA configuration is unclear. Correct the field annotation in the Online Designer, then reopen the CAPTCHA editor.';
	const AT_SETUP = "@NEDCAPTCHA";
	const AT_INSTRUCTIONS = "@NEDCAPTCHA-INSTRUCTIONS";
	const AT_FAILMESSAGE = "@NEDCAPTCHA-FAILMESSAGE";
	const AT_DISPLAY = "@NEDCAPTCHA-DISPLAY";
	const AT_CUSTOMCHALLENGE = "@NEDCAPTCHA-CUSTOM-CHALLENGE";
	const AT_CUSTOMEMBED = "@NEDCAPTCHA-CUSTOM-EMBED";

	const IMAGE_MIN_LENGTH = 3;
	const IMAGE_MAX_LENGTH = 8;
	const IMAGE_DEFAULT_LENGTH = 5;

	/** @var int The number of minutes a CAPTCHA is valid for */
	const CAPTCHA_EXPIRATION = 120; 
	const SESSION_DEFAULT_TIMEOUT_MINUTES = 120;
	const SESSION_HARD_MAX_MINUTES = 1440;
	const SESSION_IDLE_MAX_MINUTES = 120;

	private $nedcaptcha_fields = [];
	private $scripts_delayed = [];
	private $scripts_regular = [];
	private $scripts_top = [];
	private $styles = [];
	private $errors = [];
	private $warnings = [];
	private $active = false;
	private $suppress_calculation_emitter = false;
	private $public_survey_hash = null;
	/** @var array{key: string, proof: string}|null Accepted iframe input for native validation redisplay. */
	private $submitted_frame = null;
	private $accepted_submission_key = null;
	private $pending_capture = null;
	private $reupload_recovery = false;

	#region Hooks

	function redcap_every_page_before_render($project_id) {

		// Only operate on a fresh public survey page
		$page = defined("PAGE") ? PAGE : "";
		if ($page != "surveys/index.php") return;
		$sh = $_GET["s"] ?? "";

		// Real passthru endpoints terminate in REDCap's dispatcher; an empty flag does not.
		if ($sh == "") return;
		if (!empty($_GET["__passthru"])) return;
		$submitted_proof = $_POST[self::FRAME_PROOF] ?? null;
		unset($_POST[self::FRAME_PROOF]);

		/** @var \Project */
		$Proj = $GLOBALS["Proj"];
		// Obtain survey info
		$context = \Survey::getSurveyContextFromSurveyHash($sh);
		// Check if this is a valid instrument
		if (!array_key_exists($context["form_name"] ?? "__", $Proj->forms)) return;
		// Use the same first-form/first-event test as REDCap's survey controller.
		$is_public = $context['participant_email'] === null && $context['form_name'] === $Proj->firstForm
			&& $Proj->isFirstEventIdInArm($context['event_id']);
		$this->public_survey_hash = $is_public ? $sh : null;

		// Prepare context
		$instrument = $context["instrument"] = $context["form_name"]; // Rename and augment for use in ActionTagHelper
		$context["record"] = null;
		$context["instance"] = 1;
		list($page_fields, $total_pages) = \Survey::getPageFields(
			$instrument, $Proj->surveys[$context['survey_id']]['question_by_section']
		);
		// Existing responses carry a REDCap-authenticated response hash, not just a page number.
		$response_hash = $_POST['__response_hash__'] ?? null;
		$acknowledgement = $_SERVER['REQUEST_METHOD'] === 'GET' && !$_POST && isset($_GET['__endpublicsurvey']);
		if ($acknowledgement) {
			$response_hash = $_GET['__rh'] ?? null;
		}
		$verified_continuation = false;
		if ($is_public && is_string($response_hash) && $response_hash !== '') {
			$participant_id = \Survey::getParticipantIdFromHash($sh);
			$response_id = $participant_id ? \Survey::decryptResponseHash($response_hash, $participant_id) : null;
			$verified_continuation = is_numeric($response_id) && $response_id > 0;
			// REDCap signs an empty response ID when a fresh Stop Action discards.
			// That signature belongs only on the terminal GET for this participant.
			if (!$verified_continuation && $acknowledgement && $participant_id
				&& isset($_GET['__stopaction'], $_GET['__endsurvey']) && $this->discardsStoppedResponse($Proj)) {
				$verified_continuation = hash_equals(\Survey::encryptResponseHash('', $participant_id), $response_hash);
			}
		}
		// Only the dedicated Save & Return flow may defer code validation to REDCap.
		$save_and_return = !empty($Proj->surveys[$context['survey_id']]['save_and_return']);
		$returning = $save_and_return && !isset($_POST['submit-action']) && !isset($_POST['__prefill'])
			&& (isset($_GET['__return']) || (isset($_POST['__code']) && is_string($_POST['__code'])));
		
		// Check for action tags
		$tagged = ActionTagHelper::getActionTags($project_id, [
			self::AT_SETUP, 
			self::AT_INSTRUCTIONS, 
			self::AT_FAILMESSAGE,
			self::AT_DISPLAY,
			self::AT_CUSTOMCHALLENGE,
			self::AT_CUSTOMEMBED,
		], $page_fields[1], null, $context) ?? [];
		$this->nedcaptcha_fields = array_filter([
			array_keys($tagged[self::AT_SETUP] ?? [""])[0], 
			array_keys($tagged[self::AT_INSTRUCTIONS] ?? [""])[0], 
			array_keys($tagged[self::AT_FAILMESSAGE] ?? [""])[0],
			...array_keys($tagged[self::AT_DISPLAY] ?? [""]),
			array_keys($tagged[self::AT_CUSTOMCHALLENGE] ?? [""])[0],
			// AT_CUSTOMEMBED will be considered later
		], function($v) { return !empty($v); });
		$session_passed = $is_public && isset($tagged[self::AT_SETUP]) && $this->validateSolvedSession($project_id, $sh);
		if ($returning || $verified_continuation || !$is_public || !isset($tagged[self::AT_SETUP])) {
			$this->prepareSurveyFields($Proj, $instrument, $tagged);
			return;
		}

		// Load the state of the challenge submitted with this form.
		$client_key = $_POST[self::CLIENT_KEY] ?? null;
		$allow_frame = $this->getProjectSetting('allow-iframe-embedding') && $this->isHttpsRequest();
		if (!is_string($client_key) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $client_key)) {
			$client_key = \Crypto::getGuid();
		}
		$prefix = self::STORE_KEY . "{$sh}_";
		$store_key = $prefix . $client_key;
		$cutoff = time() - self::CAPTCHA_EXPIRATION * 60;
		foreach ($_SESSION[self::CHALLENGE_SESSION_KEY] ?? [] as $key => $issued_at) {
			if ($issued_at < $cutoff) unset($_SESSION[self::CHALLENGE_SESSION_KEY][$key]);
		}
		foreach ($_SESSION[self::PENDING_SUBMISSION_SESSION_KEY] ?? [] as $key => $submission) {
			if ($submission['created_at'] < $cutoff) unset($_SESSION[self::PENDING_SUBMISSION_SESSION_KEY][$key]);
		}
		$session_owned = isset($_SESSION[self::CHALLENGE_SESSION_KEY][$store_key]);
		$fields = "expected, passed, type, capture_field, capture_response";
		$stored = null;
		$has_frame_proof = $allow_frame && $_SERVER['REQUEST_METHOD'] === 'POST' && EmbeddedChallenge::isProof($submitted_proof);
		if ($allow_frame && ($has_frame_proof || $session_owned)) {
			$stored = EmbeddedChallenge::load($this->framework, $project_id, $store_key, $fields);
			if ($has_frame_proof && EmbeddedChallenge::matches($submitted_proof, $stored, $cutoff)) {
				$this->submitted_frame = ['key' => $client_key, 'proof' => $submitted_proof];
			}
			elseif (!$session_owned) {
				$stored = null;
			}
		}
		elseif ($session_owned) {
			$stored = $this->framework->queryLogs("SELECT $fields WHERE message = ?", $store_key)->fetch_assoc();
		}
		if (!empty($stored['passed']) || $session_passed) {
			if (!empty($stored['passed'])) {
				$this->restorePendingSubmission($store_key, $Proj, $instrument, $tagged, $client_key, $this->submitted_frame['proof'] ?? null);
				$this->acceptSubmission($store_key, $stored, $Proj, $tagged);
			}
			$this->prepareSurveyFields($Proj, $instrument, $tagged);
			return;
		}

		// Validate parameters
		$captcha_field = array_keys($tagged[self::AT_SETUP])[0];
		$params = $this->validate_params($tagged[self::AT_SETUP][$captcha_field][0], true);
		// Some debug logging
		if ($params["debug"]) {
			$this->scripts_top[] = "console.log('nedCAPTCHA 2: Parameters:',".json_encode(array_merge($params, ["custom" => "[REDCATED]"])).");";
		}
		if ($params["type"] == "none") {
			$this->scripts_top[] = "console.log('nedCAPTCHA 2: No CAPTCHA required.');";
			$this->prepareSurveyFields($Proj, $instrument, $tagged);
			return;
		}
		$this->active = true;

		$lost_ownership = !$session_owned && $stored === null && (isset($_POST[self::CLIENT_KEY]) || isset($_POST[$captcha_field]));
		if ($stored === null && !$session_owned) {
			$previous_store_key = $store_key;
			$client_key = \Crypto::getGuid();
			$store_key = $prefix . $client_key;
			if (isset($_SESSION[self::PENDING_SUBMISSION_SESSION_KEY][$previous_store_key])) {
				$_SESSION[self::PENDING_SUBMISSION_SESSION_KEY][$store_key] = $_SESSION[self::PENDING_SUBMISSION_SESSION_KEY][$previous_store_key];
				unset($_SESSION[self::PENDING_SUBMISSION_SESSION_KEY][$previous_store_key]);
			}
		}
		$stored = $stored ?? ["expected" => null, "passed" => false];

		// Validate and/or generate the CAPTCHA
		// Get response
		$response = $_POST[$captcha_field] ?? '';
		$response = is_string($response) ? trim($response) : '';
		$expected = $stored["expected"];
		$response_type = $stored['type'] ?? $params['type'];
		if ($response_type == "custom") {
			if ($params["caseInsensitive"]) {
				$response = mb_strtolower($response);
				if ($expected !== null) $expected = mb_strtolower((string)$expected);
			}
		}
		else {
			$response = strtolower($response);
		}
		// Check response
		$matches = $expected !== null && (string)$expected !== '' && ($response_type === "math"
			? $expected == $response
			: (string)$expected === $response);
		$passed = $stored["passed"] || $matches;
		// Hold only a signed first-page survey submission, never the CAPTCHA POST
		// itself. Keep answers out of the persistent module log and the CAPTCHA HTML.
		$stop_requested = isset($_GET['__stopaction'], $_GET['__endsurvey'])
			&& in_array($_POST['submit-action'] ?? null, ['submit-action', 'submit-btn-saverecord'], true);
		$pending = $_SESSION[self::PENDING_SUBMISSION_SESSION_KEY][$store_key] ?? [];
		if (!isset($pending['post']) && $this->isRecoverableSubmission($_POST, $save_and_return, $stop_requested)) {
			$post = $this->filterPendingSubmission($_POST, $Proj, $instrument, $tagged);
			$continue_stop = !empty($pending['reupload_stop']) && $post['submit-action'] === 'submit-btn-saverecord';
			$stop = ($stop_requested || $continue_stop) && $this->hasSelectedStopChoice($post, $Proj);
			if (!$stop_requested || $stop) {
				$_SESSION[self::PENDING_SUBMISSION_SESSION_KEY][$store_key] = ['created_at' => time(), 'post' => $post, 'stop' => $stop];
			}
		}
		// An unsolved CAPTCHA POST must never reach REDCap's record-saving paths.
		$_POST = [];
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->clearSurveyRoutingFlags();
		$_SESSION[self::CHALLENGE_SESSION_KEY][$store_key] = $_SESSION[self::CHALLENGE_SESSION_KEY][$store_key] ?? time();

		// Reset expected?
		$expected = ($passed || $params["reuse"]) ? $stored["expected"] : null;

		$captcha = new CaptchaGenerator($params, $expected);
		$params['type'] = $captcha->type;
		if ($captcha->error !== null) {
			$this->warnings[] = 'The configured CAPTCHA could not be rendered. Using a text math puzzle instead.';
		}
		// A solved form gets a new secret, so its earlier CAPTCHA form cannot submit survey answers.
		$form_proof = $allow_frame ? bin2hex(random_bytes(32)) : null;
		$frame_metadata = $allow_frame ? [
			'frame_digest' => hash('sha256', $form_proof),
			'frame_issued' => $stored['frame_issued'] ?? time(),
		] : [];
		$stored = [
			"expected" => $captcha->expected,
			"passed" => $passed,
			"type" => $captcha->type,
			"capture_field" => $passed && $params['capture'] ? $captcha_field : null,
			"capture_response" => $passed && $params['capture'] ? $response : null,
		] + $frame_metadata;
		$this->framework->removeLogs("message = ?", $store_key);
		$this->framework->log($store_key, $stored);

		if ($passed) {
			// CAPTCHA was solved
			$this->createSolvedSession($project_id, $sh);
			$resumed = $this->restorePendingSubmission($store_key, $Proj, $instrument, $tagged, $client_key, $form_proof);
			if ($resumed) $this->acceptSubmission($store_key, $stored, $Proj, $tagged);
			$this->prepareSurveyFields($Proj, $instrument, $tagged);
			if ($resumed) {
				// Resume REDCap's native submission or file re-upload prefill path
				// before any survey HTML is built.
				$this->active = false;
				return;
			}
			if ($this->submitted_frame !== null && !$session_owned) {
				if ($total_pages > 1) {
					$this->addEmbeddedSurveyLink($sh, 'REDCap may ask for a return code after the first page in this embedded survey. Open the survey in a new tab before entering answers. ');
				}
				else {
					foreach (array_keys($Proj->forms[$instrument]['fields']) as $field) {
						if (($Proj->metadata[$field]['element_type'] ?? '') === 'file') {
							$this->addEmbeddedSurveyLink($sh, 'File uploads in this survey need a REDCap session. To upload a file, open the survey in a new tab before entering answers. ');
							break;
						}
					}
				}
			}
			// Trick REDCap into showing the survey instructions
			$_SERVER["REQUEST_METHOD"] = "GET";
			// Clear all warnings
			$this->warnings = [];
			// Carry the browser-bound proof into the first real survey submission.
			$this->scripts_regular[] = $this->clientKeyInputScript($client_key, $form_proof);
			if ($params["debug"]) {
				$this->scripts_top[] = "console.log('nedCAPTCHA 2: CAPTCHA passed.');";
				if ($params["capture"]) {
					$this->scripts_top[] = "console.log('nedCAPTCHA 2: Response captured:', " . self::encodeJavascriptValue($response) . ");";
				}
			}
			return;
		}

		$has_pending = isset($_SESSION[self::PENDING_SUBMISSION_SESSION_KEY][$store_key]);
		if ($lost_ownership) {
			$message = $has_pending
				? 'Your survey session was interrupted. You may need to enter your answers again. '
				: 'This embedded survey could not keep your CAPTCHA session. ';
			$this->addEmbeddedSurveyLink($sh, $message);
		}
		if ($has_pending) {
			// A browser that lost its native session may also lose this new recovery buffer.
			$condition = $lost_ownership ? 'window.self === window.top' : 'true';
			$this->scripts_regular[] = "if ($condition) $('form#form').before($('<div>', {class: 'alert alert-info', role: 'status'}).text('Your answers have been kept temporarily. Complete the CAPTCHA again to continue your submission.'));";
		}
		$this->scripts_delayed[] = $this->clientKeyInputScript($client_key, $form_proof);

		// Setup the CAPTCHA for display
		if ($params["type"] == "math") {
			$this->scripts_delayed[] = "$('input[name=\"{$captcha_field}\"]')".
				".attr('type', 'number')" .
				".attr('step', '1')" .
				".attr('inputmode', 'numeric')" .
				".attr('pattern', '\d*');";
		}
		else if ($params["type"] == "image") {
			$this->scripts_delayed[] = "$('input[name=\"{$captcha_field}\"]')
				.attr('pattern', '[".CaptchaGenerator::IMAGE_CHARS."]*');";
		}
		else if ($params["type"] == "custom") {
			// Apply AT_CUSTOMCHALLENGE action tag
			foreach ($tagged[self::AT_CUSTOMCHALLENGE] ?? [] as $this_field => $_) {
				if (in_array($this_field, $this->nedcaptcha_fields, true)) {
					$this->scripts_delayed[] = "$('input[name=\"{$this_field}\"]').val(".json_encode($captcha->challenge)."); doBranching('$this_field');";
				}
			}
			// Check for AT_CUSTOMEMBED
			$embed = [];
			foreach ($tagged[self::AT_CUSTOMEMBED] ?? [] as $this_field => $these_params) {
				// Skip fields that are already tagged with other action tags
				if (in_array($this_field, $this->nedcaptcha_fields, true)) continue;
				// Check for matching challenge
				foreach ($these_params as $this_param) {
					if (isset($this_param[0]) && $this_param[0] === '"') {
						$this_param = json_decode($this_param, true);
						if (!is_string($this_param)) continue;
					}
					if ($this_param === $captcha->challenge) {
						$embed[] = $this_field;
						$this->nedcaptcha_fields[] = $this_field;
					}
				}
			}
		}
		// Add the CAPTCHA to the label and then move it in front of the input
		$challenge_html = $params["type"] === "custom" ? $this->framework->escape($captcha->challenge) : $captcha->challenge;
		$Proj->metadata[$captcha_field]["element_label"] .= 
			"<div class=\"nedcaptcha2-challenge\" data-target=\"$captcha_field\">{$challenge_html}</div>";
		$this->scripts_regular[] = "$('input[name=\"{$captcha_field}\"]').before($('div.nedcaptcha2-challenge[data-target=\"{$captcha_field}\"]'));";

		// Move any fields to be embedded for custom challanges
		if ($params["type"] == "custom" && count($embed) > 0) {
			$this->scripts_regular[] = "$('div.nedcaptcha2-challenge[data-target=\"{$captcha_field}\"]').html('');";
			foreach ($embed as $this_field) {
				$this->scripts_regular[] = "$('div.nedcaptcha2-challenge[data-target=\"{$captcha_field}\"]').append($('#$this_field-tr td.labelrc').hide().has('[data-kind=\"field-label\"]').children());";
			}
		}
		$jsmo = $this->framework->getJavascriptModuleObjectName();

		$highlight_input = "$('i.nedcaptcha2-highlight').remove(); $('input[name=\"{$captcha_field}\"]').css({ 'outline': '2px solid red'}).after($('<i class=\"fa-solid fa-exclamation-circle fa-lg ms-2 text-danger nedcaptcha2-highlight\"></i>')).get(0).focus();";
	
		// Substitute survey instructions?
		if (isset($tagged[self::AT_INSTRUCTIONS])) {
			$instructions_field = array_keys($tagged[self::AT_INSTRUCTIONS])[0];
			$this->styles[] = "form#form [sq_id=\"{$captcha_field}\"] input[name=\"{$captcha_field}\"] { max-width: 150px; }";
			$this->styles[] = "[sq_id=\"{$instructions_field}\"] { display: none !important; }";
			$this->styles[] = "#surveyinstructions { display: none !important; }";
			$this->styles[] = "#surveyinstructions-reveal { display: none !important; }";
			$this->styles[] = "#nedcaptcha2-instructions { padding: 0 10px 15px; }";
			$this->styles[] = ".nedcaptcha2-challenge { margin: 0 5px 10px 5px;}";
			$this->scripts_regular[] = "$('#surveyinstructions').after($('<div id=\"nedcaptcha2-instructions\"></div>'));";
			$this->scripts_top[] = 
				<<<END
					$jsmo.afterRender(function() {
						$('#nedcaptcha2-instructions').html('').append($('[sq_id="{$instructions_field}"]').find('[data-kind="field-label"]').clone());
					});
				END;
		}
		$this->scripts_regular[] = 
				<<<END
					$('button[name=submit-btn-savereturnlater]').remove();
					$('input[type="hidden"]').each(function() {
						if ($(this).attr('name') != 'redcap_csrf_token') {
							$(this).remove();
						}
					});
					window['nc2__dataEntrySubmit'] = window['dataEntrySubmit'];
					window['dataEntrySubmit'] = function() {
						if ($('input[name="{$captcha_field}"]').val() == '') {
							$highlight_input
							$('button[name=submit-btn-saverecord]').button('enable');
							return false;
						}
						else {
							return window['nc2__dataEntrySubmit']();
						}
					};
				END;
		// Remove Save & Continue Later button
		$this->styles[] = "button[name=submit-btn-savereturnlater] { display: none; }";
		$this->scripts_regular[] = "$('button[name=submit-btn-savereturnlater]').remove();";

		// Fail message? Hide it
		$fail_action = "hide";
		if ($response != "" && !$passed) $fail_action = "show";
		if (isset($tagged[self::AT_FAILMESSAGE])) {
			$failmessage_field = array_keys($tagged[self::AT_FAILMESSAGE])[0];
			// Original row
			$this->scripts_regular[] = "$('[sq_id=\"{$failmessage_field}\"]').{$fail_action}();";
			// In case it's embedded
			$this->scripts_regular[] = "$('.rc-field-embed[var=\"{$failmessage_field}\"]').{$fail_action}();";
		}
		if ($fail_action == "show") {
			$this->scripts_regular[] = $highlight_input;
			if ($params["debug"]) {
				$this->scripts_top[] = "console.log('nedCAPTCHA 2: CAPTCHA failed. Retrying...');";
			}
		}
		else if ($params["debug"]) {
			$this->scripts_top[] = "console.log('nedCAPTCHA 2: Presenting CAPTCHA ...');";
		}

		$keep_fields = [ ...$this->nedcaptcha_fields ];
		$keep_fields[] = $Proj->table_pk;
		if ($total_pages == 1) {
			$keep_fields[] = "{$instrument}_complete";
		}
		$Proj->metadata = array_intersect_key($Proj->metadata, array_flip($keep_fields));
		$Proj->forms[$instrument]['fields'] = array_intersect_key($Proj->forms[$instrument]['fields'], array_flip($keep_fields));
		$this->suppress_calculation_emitter = true;
	}

	function redcap_save_record($project_id, $record, $instrument, $event_id, $group_id, $survey_hash, $response_id, $repeat_instance) {
		if ($this->accepted_submission_key === null || $survey_hash !== $this->public_survey_hash) return;
		if ($this->pending_capture !== null) {
			list($project, $field, $response) = $this->pending_capture;
			$data = [$record => [$event_id => [$field => $response]]];
			if ($project->isRepeatingFormOrEvent($event_id, $instrument)) {
				$repeat_form = $project->isRepeatingForm($event_id, $instrument) ? $instrument : '';
				$data = [$record => ['repeat_instances' => [$event_id => [$repeat_form => [$repeat_instance => [$field => $response]]]]]];
			}
			// The data API also uses Project's cache. Give it the original metadata only
			// during this save, then restore the survey layout before REDCap continues.
			$survey_project = $GLOBALS['Proj'];
			$cached_project = \Project::$project_cache[$project_id] ?? null;
			try {
				$GLOBALS['Proj'] = \Project::$project_cache[$project_id] = $project;
				$result = \REDCap::saveData([
					'project_id' => $project_id, 'dataFormat' => 'array', 'data' => $data,
					'performAutoCalc' => false,
				]);
				if (!is_array($result) || !empty($result['errors'])) throw new \RuntimeException('CAPTCHA capture failed');
			}
			catch (\Throwable $error) {
				// Capture failure must not interrupt an otherwise saved survey.
				$this->framework->log('CAPTCHA response capture failed', ['record' => $record, 'field' => $field]);
			}
			finally {
				$GLOBALS['Proj'] = $survey_project;
				if ($cached_project === null) unset(\Project::$project_cache[$project_id]);
				else \Project::$project_cache[$project_id] = $cached_project;
				$this->pending_capture = null;
			}
		}
		$this->consumeProof($this->accepted_submission_key);
	}

	private function consumeProof($store_key) {
		// A completed first submission cannot be replayed to create another response.
		$this->framework->removeLogs('message = ?', $store_key);
		$this->submitted_frame = null;
		unset($_SESSION[self::CHALLENGE_SESSION_KEY][$store_key]);
		unset($_SESSION[self::PENDING_SUBMISSION_SESSION_KEY][$store_key]);
		$this->accepted_submission_key = null;
	}

	function redcap_survey_page_top($project_id, $record, $instrument, $event_id, $group_id, $survey_hash, $response_id, $repeat_instance = 1)  {

		// Check if this is a fresh (i.e., not associated with any record) public survey
		$is_fresh_public = $record == null && $survey_hash !== null && $survey_hash === $this->public_survey_hash;
		// Skip the CAPTCHA if a record is already defined or it is set to inactive.
		if (!$is_fresh_public) return;


		if (!empty($this->warnings)) {
			foreach ($this->warnings as $warning) {
				print \RCView::script("console.warn('nedCAPTCHA 2: ' + ".json_encode($warning).");");
			}
		}
		if (!empty($this->errors)) {
			foreach ($this->errors as $error) {
				print \RCView::script("console.error('nedCAPTCHA 2: ' + ".json_encode($error).");");
			}
			return;
		}

		if (!$this->active) return;

		if ($this->suppress_calculation_emitter) {
			// REDCap creates and populates this emitter after redcap_every_page_before_render().
			// Reset it here, after buildFormData() but before REDCap exports its JavaScript.
			// Using REDCap's native class keeps the empty client-side contract version-compatible.
			$GLOBALS["cp"] = new \Calculate();
		}

		$this->initializeJavascriptModuleObject();

		// Inject CSS and JavaScript - this is done here after jQuery has been loaded
		print "<!-- nedCAPTCHA 2 -->\n";
		print \RCView::style(join("\n", $this->styles));
		print \RCView::script(join("\n", $this->scripts_top));
	}

	function redcap_survey_page($project_id, $record, $instrument, $event_id, $group_id, $survey_hash, $response_id, $repeat_instance = 1)  {
		// Native validation can redisplay the first form before a successful save.
		if (!$this->active && $this->submitted_frame !== null && !$this->reupload_recovery && $survey_hash === $this->public_survey_hash) {
			$frame = $this->submitted_frame;
			print \RCView::script($this->clientKeyInputScript($frame['key'], $frame['proof']), true);
		}
		// Native prefill can have a tentative record ID without saving a response.
		if ($this->reupload_recovery && $survey_hash === $this->public_survey_hash) {
			print \RCView::script(join("\n", $this->scripts_regular), true);
			return;
		}

		// Check if this is a fresh (i.e., not associated with any record) public survey
		$is_fresh_public = $record == null && $survey_hash !== null && $survey_hash === $this->public_survey_hash;
		// Skip the CAPTCHA if a record is already defined or it is set to inactive.
		if (!$is_fresh_public || !$this->active) return;

		// Inject CSS and JavaScript - this is done here after jQuery has been loaded
		print "<!-- nedCAPTCHA 2 -->\n";
		print \RCView::script(join("\n", $this->scripts_regular));
		print \RCView::script(join("\n", $this->scripts_delayed), true);
	}

	function redcap_every_page_top($project_id) {
		$page = defined("PAGE") ? PAGE : "";
		
		if ($page == "Design/online_designer.php" && isset($_GET["page"])) {
			$this->inject_online_designer($project_id);
		}
	}

	function redcap_module_ajax($action, $payload, $project_id, $record, $instrument, $event_id, $repeat_instance, $survey_hash, $response_id, $survey_queue_hash, $page, $page_full, $user_id, $group_id) {
		if ($action === 'get-params' || $action === 'set-params') {
			if (!$project_id) return ["errors" => ["A project is required."], "warnings" => []];
			$edit_project = new \Project($project_id, true);
			$edit_error = $this->getConfigurationEditError($project_id, $edit_project);
			if ($edit_error !== null) return ["errors" => [$edit_error], "warnings" => []];
		}

		#region get-params
		if ($action == "get-params") {
			$field = $payload["field"];

			$tagged = ActionTagHelper::getActionTags($project_id, [self::AT_SETUP], $field, null, null, true)[self::AT_SETUP] ?? [];

			if (count($tagged) == 0) return "ERROR";
			if ($tagged[$field][0] === null) return ["errors" => [self::ANNOTATION_REPAIR_ERROR], "warnings" => []];

			$params = $this->validate_params($tagged[$field][0], false);
			unset($params["debug"]);
			$defaults = $this->validate_params($tagged[$field][0], true);
			unset($defaults["debug"]);
			$valid_keys = array_keys($defaults);
			// Generate HTML by capturing the output from including setup-ui.php
			ob_start();
			require "setup-ui.php";
			$html = ob_get_contents();
			ob_end_clean();

			return [
				"params" => $params,
				"keys" => $valid_keys,
				"html" => $html,
				"warnings" => $this->warnings,
				"errors" => $this->errors,
			];
		}
		#endregion
		#region set-params
		if ($action == "set-params") {
			$field = $payload["field"];
			// Validate
			$tagged = ActionTagHelper::getActionTags($project_id, [self::AT_SETUP], $field, null, null, true)[self::AT_SETUP] ?? [];
			if (count($tagged) == 0) return [
				"errors" => ["Invalid request."],
				"warnings" => [],
			];
			// Get defaults and reset warnings
			$defaults = $this->validate_params(["type" => "math"], true);
			$this->warnings = [];
			// Convert custom challenge-response pairs to array
			if (is_string($payload["params"]["custom"] ?? null)) {
				$custom_array = [];
				$custom_string = trim($payload["params"]["custom"]);
				if ($custom_string != "") {
					$pairs = explode("\n", $custom_string);
					$line = 0;
					foreach ($pairs as $pair) {
						$line++;
						if ($pair == "") continue; // skip empty lines
						$parts = explode("=", $pair, 2);
						$custom_challenge = trim($parts[0]);
						$custom_response = trim($parts[1] ?? "");
						if ($custom_challenge == "" || $custom_response == "") {
							$this->warnings[] = "Invalid custom challenge-response pair in line $line.";
						}
						else {
							$custom_array[] = [
								"challenge" => trim($parts[0]),
								"response" => trim($parts[1]),
							];
						}
					}
					$payload["params"]["custom"] = $custom_array;
				}
				else {
					unset($payload["params"]["custom"]);
				}
			}
			$params = $this->validate_params($payload["params"], false);
			unset($params["debug"]);
			// Minimize data
			foreach ($params as $key => $value) {
				if ($key == "type") continue;
				if ($key == "custom") {
					if (count($value) == 0) unset($params[$key]);
				}
				else if ((string)$value == (string)$defaults[$key]) {
					unset($params[$key]);
				}
			}
			if (count($this->errors) || count($this->warnings)) {
				return [
					"warnings" => $this->warnings,
					"errors" => $this->errors,
				];
			}
			// Get current annotations
			$Proj = new \Project($project_id);
			$misc_current = $Proj->isDraftMode() 
				? ($Proj->metadata_temp[$field]["misc"] ?? "")
				: ($Proj->metadata[$field]["misc"] ?? "");
			// Replace the first parsed setup tag, including a tag without parameters.
			$setup_tags = ActionTagHelper::parseActionTags($misc_current, self::AT_SETUP);
			if (empty($setup_tags)) {
				return [
					"errors" => ["The @NEDCAPTCHA action tag could not be found. Please reload the page and try again."],
					"warnings" => [],
				];
			}
			$setup_tag = $setup_tags[0];
			if ($setup_tag['params'] === null) return ["errors" => [self::ANNOTATION_REPAIR_ERROR], "warnings" => []];
			$replacement = self::AT_SETUP."=".json_encode($params, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
			$misc_new = substr_replace($misc_current, $replacement, $setup_tag["offset"], strlen($setup_tag["match"]));
			// Store
			$table_name = $Proj->isDraftMode() ? "redcap_metadata_temp" : "redcap_metadata";
			$sql = "UPDATE $table_name SET misc = ? WHERE field_name = ? AND project_id = ?";
			$q = db_query($sql, [$misc_new, $field, $project_id]);
			if ($q) {
				if ($misc_new !== $misc_current) {
					$changes = "field_name = $field\nmetadata_table = $table_name\n"
						. "before = " . self::configurationAuditValue($tagged[$field][0]) . "\n"
						. "after = " . self::configurationAuditValue($params);
					\REDCap::logEvent('Update nedCAPTCHA configuration', $changes, null, null, null, $project_id);
				}
				return [ "errors" => [], "warnings" => [] ];
			}
			else {
				return [
					"errors" => ["Failed to update metadata."],
					"warnings" => [],
				];
			}
		}
		#endregion

		return [
			"errors" => ["Invalid action."],
			"warnings" => [],
		];
	}

	#endregion

	#region Crons

	function nedcaptcha2_cron_clean_log($cron_attributes) {
		// Clear all expired log entries
		$timestamp = date("Y-m-d H:i:s", time() - (self::CAPTCHA_EXPIRATION * 60));
		$sql = "project_id > 0 and message LIKE '".self::STORE_KEY."%' and timestamp < ?";
		$this->framework->removeLogs($sql, [$timestamp]);

		// Solved-session rows are refreshed whenever a valid session is used, so
		// stale rows older than the idle limit can be removed by log timestamp.
		$session_timestamp = date("Y-m-d H:i:s", time() - (self::SESSION_IDLE_MAX_MINUTES * 60));
		$session_sql = "project_id > 0 and message LIKE '".self::SESSION_STORE_KEY."%' and timestamp < ?";
		$this->framework->removeLogs($session_sql, [$session_timestamp]);
	}

	#endregion

	#region Private Methods

	/** Add the key to the form and send the optional proof only from a framed document. */
	private function clientKeyInputScript($key, $frame_proof = null) {
		$name = self::encodeJavascriptValue(self::CLIENT_KEY);
		$value = self::encodeJavascriptValue($key);
		$script = "$('<input>', {type: 'hidden', name: $name}).val($value).appendTo('form#form');";
		if ($frame_proof !== null) {
			$name = self::encodeJavascriptValue(self::FRAME_PROOF);
			$value = self::encodeJavascriptValue($frame_proof);
			$script .= "if (window.self !== window.top) $('<input>', {type: 'hidden', name: $name}).val($value).appendTo('form#form');";
		}
		return $script;
	}

	private function addEmbeddedSurveyLink($hash, $message) {
		$base = defined('APP_PATH_SURVEY_FULL') ? APP_PATH_SURVEY_FULL : '';
		$url = self::encodeJavascriptValue($base . '?s=' . rawurlencode($hash));
		$text = self::encodeJavascriptValue($message);
		$this->scripts_regular[] = "if (window.self !== window.top) {
			const notice = $('<div>', {class: 'alert alert-warning', role: 'alert'}).text($text);
			$('<a>', {href: $url, target: '_blank', rel: 'noopener noreferrer'})
				.text('Open survey in a new tab').appendTo(notice);
			$('form#form').before(notice);
		}";
	}

	private function prepareSurveyFields($project, $instrument, $tagged) {
		$fields = &$project->forms[$instrument]['fields'];
		foreach (array_merge($this->nedcaptcha_fields, array_keys($tagged[self::AT_CUSTOMEMBED] ?? [])) as $field) {
			unset($project->metadata[$field], $fields[$field]);
		}
		if ($this->pending_capture === null || !isset($_GET['__stopaction'], $_GET['__endsurvey'])) return;

		// A Stop Action can complete and seal an e-Consent response before the
		// save hook. Include the verified answer in REDCap's original write.
		list($original, $capture, $response) = $this->pending_capture;
		list($pages) = \Survey::getPageFields($instrument, $project->surveys[$project->forms[$instrument]['survey_id']]['question_by_section']);
		$page = $pages[1] ?? [];
		if (!$page) return;
		// Keep the visible sections intact even when the CAPTCHA had its own section.
		$offset = array_search(end($page), array_keys($fields), true) + 1;
		$fields = array_slice($fields, 0, $offset, true)
			+ [$capture => $original->forms[$instrument]['fields'][$capture]]
			+ array_slice($fields, $offset, null, true);
		$project->metadata[$capture] = $original->metadata[$capture];
		$project->metadata[$capture]['element_preceding_header'] = '';
		$project->metadata[$capture]['misc'] .= ' @HIDDEN-SURVEY';
		$_POST[$capture] = htmlspecialchars($response, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$this->pending_capture = null;
	}

	private function clearSurveyRoutingFlags() {
		foreach (['__add_participant', '__participant_identifier', '__return', '__endpublicsurvey', '__rh', '__endsurvey', '__stopaction', '__page__', '__prevpage', '__reqmsg', '__passthru', 'id'] as $flag) {
			unset($_GET[$flag]);
		}
	}

	// Inspect only first-page answers retained by filterPendingSubmission.
	private function hasSelectedStopChoice($answers, $project) {
		foreach ($answers as $name => $value) {
			$field = $name;
			if (strpos($name, '__chk__') === 0) {
				list($field, $code) = explode('_RC_', substr($name, 7), 2);
				if ($value !== \DataEntry::replaceDotInCheckboxCodingReverse($code)) continue;
			}
			$codes = $project->metadata[$field]['stop_actions'] ?? '';
			if ($codes !== '' && in_array($value, \DataEntry::parseStopActions($codes), true)) return true;
		}
		return false;
	}

	private function isRecoverableSubmission($post, $save_and_return, $stop_requested) {
		$actions = ['submit-btn-saverecord'];
		if ($stop_requested) $actions[] = 'submit-action';
		if ($save_and_return) $actions[] = 'submit-btn-savereturnlater';
		return $_SERVER['REQUEST_METHOD'] === 'POST'
			&& in_array($post['submit-action'] ?? null, $actions, true)
			&& in_array($post['__page__'] ?? null, [1, '1'], true)
			&& is_string($post['__page_hash__'] ?? null)
			&& \Survey::verifyPageNumHash($post['__page_hash__'], 1);
	}

	private function filterPendingSubmission($post, $project, $instrument, $tagged) {
		// Determine the first ordinary page using REDCap's own page calculation,
		// with the same helper removal used on solved survey requests.
		$layout = clone $project;
		$excluded = array_merge($this->nedcaptcha_fields, array_keys($tagged[self::AT_CUSTOMEMBED] ?? []));
		foreach ($excluded as $field) {
			unset($layout->metadata[$field], $layout->forms[$instrument]['fields'][$field]);
		}
		$previous_project = $GLOBALS['Proj'];
		try {
			$GLOBALS['Proj'] = $layout;
			list($pages) = \Survey::getPageFields($instrument, $layout->surveys[$layout->forms[$instrument]['survey_id']]['question_by_section']);
		}
		finally {
			$GLOBALS['Proj'] = $previous_project;
		}
		$fields = array_fill_keys($pages[1] ?? [], true);
		unset($fields[$project->table_pk], $fields[$instrument . '_complete']);
		$filtered = [];
		foreach ($post as $name => $value) {
			$field = $name;
			if (strpos($name, '__chk__') === 0) {
				if (strpos($name, '_RC_') === false) continue;
				list($field) = explode('_RC_', substr($name, 7), 2);
				if (($project->metadata[$field]['element_type'] ?? '') !== 'checkbox') continue;
			}
			if (isset($fields[$field]) && is_string($value)) $filtered[$name] = $value;
		}
		// Preserve native validation/upload context, without replaying identity,
		// participant, prefill, CAPTCHA, CSRF, or arbitrary request controls.
		foreach (['__start_time__', '__start_time_hash__', '__file_upload_context__', 'file_upload_delete_reason'] as $name) {
			if (is_string($post[$name] ?? null)) $filtered[$name] = $post[$name];
		}
		if (is_array($post['empty-required-field'] ?? null)) {
			$filtered['empty-required-field'] = array_values(array_filter($post['empty-required-field'], function($field) use ($fields) {
				return is_string($field) && isset($fields[$field]);
			}));
		}
		$filtered['submit-action'] = $post['submit-action'];
		$filtered['__page__'] = 1;
		$filtered['__page_hash__'] = $post['__page_hash__'];
		return $filtered;
	}

	private function restorePendingSubmission($store_key, $project, $instrument, $tagged, $client_key, $frame_proof) {
		$submission = $_SESSION[self::PENDING_SUBMISSION_SESSION_KEY][$store_key] ?? null;
		if ($submission === null) return false;
		// After native file prefill the fresh POST owns the answers and upload ticket.
		if (!empty($submission['reupload_stop'])) {
			if ($this->isRecoverableSubmission($_POST, false, false)) {
				$answers = $this->filterPendingSubmission($_POST, $project, $instrument, $tagged);
				if ($this->hasSelectedStopChoice($answers, $project)) $this->restoreStopAction();
			}
			return false;
		}
		// Recheck field eligibility in case the design changed during verification.
		$_POST = $this->filterPendingSubmission($submission['post'], $project, $instrument, $tagged);
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->clearSurveyRoutingFlags();
		$stop = !empty($submission['stop']) && $this->hasSelectedStopChoice($_POST, $project);
		$discard = $stop && $this->discardsStoppedResponse($project);
		if (!$discard && $this->prefillForFileReupload($_POST, $project, $client_key, $frame_proof)) {
			// The filled form now owns the values. Do not replay its old ticket or
			// overwrite a new upload when the respondent explicitly submits again.
			if ($stop) {
				$_SESSION[self::PENDING_SUBMISSION_SESSION_KEY][$store_key] = ['created_at' => $submission['created_at'], 'reupload_stop' => true];
			} else {
				unset($_SESSION[self::PENDING_SUBMISSION_SESSION_KEY][$store_key]);
			}
			return true;
		}
		if ($stop) $this->restoreStopAction();
		if ($_POST['submit-action'] === 'submit-btn-savereturnlater') $_GET['__return'] = 1;
		return true;
	}

	private function restoreStopAction() {
		$_GET['__stopaction'] = $_GET['__endsurvey'] = 1;
		// The public completion redirect carries the query from REQUEST_URI.
		// A recovery CAPTCHA posts to the plain survey URL.
		$_SERVER['REQUEST_URI'] .= '&__stopaction=1&__endsurvey=1';
	}

	private function prefillForFileReupload($post, $project, $client_key, $frame_proof) {
		$files = [];
		foreach ($post as $field => $value) {
			if (($project->metadata[$field]['element_type'] ?? '') === 'file' && $value !== '' && $value !== '0') $files[] = $field;
		}
		$context_class = '\\Vanderbilt\\REDCap\\Classes\\FileFields\\FileFieldUploadContext';
		if (!$files || !class_exists($context_class) || $context_class::fromTicket($post['__file_upload_context__'] ?? '') !== null) return false;

		// Native upload receipts belong to the lost session. Re-enter through
		// REDCap's prefill flow to obtain a new upload context, without auto-saving.
		$prefill = ['__prefill' => '1'];
		foreach ($post as $field => $value) {
			if (strpos($field, '__chk__') === 0) {
				list($name, $choice) = explode('_RC_', substr($field, 7), 2);
				// Native prefill uses export-style checkbox names and a checked flag.
				if ($value !== '') $prefill[$name . '___' . str_replace('|', '.', $choice)] = '1';
			}
			elseif (isset($project->metadata[$field]) && !in_array($field, $files, true)) {
				$prefill[$field] = $value;
			}
		}
		$_POST = $prefill;
		$this->reupload_recovery = true;
		$message = $post['submit-action'] === 'submit-btn-savereturnlater'
			? 'Your other answers have been restored. Please upload the highlighted files again, then choose Save & Return Later.'
			: 'Your other answers have been restored. Please upload the highlighted files again, then continue the survey.';
		$encoded_files = self::encodeJavascriptValue($files);
		$encoded_message = self::encodeJavascriptValue($message);
		$this->scripts_regular[] = "(function() { const form = $('form#form');"
			. $this->clientKeyInputScript($client_key, $frame_proof)
			. " $('<div>', {class: 'alert alert-warning', role: 'alert'}).text($encoded_message).prependTo(form);"
			. " const fields = $encoded_files; form.find('[sq_id]').each(function() { if (fields.includes($(this).attr('sq_id'))) $(this).css('outline', '2px solid #b58100'); });"
			. " })();";
		return true;
	}

	private function discardsStoppedResponse($project) {
		$survey_id = $project->forms[$project->firstForm]['survey_id'];
		return !empty($project->surveys[$survey_id]['stop_action_delete_response']);
	}

	private function acceptSubmission($store_key, $stored, $project, $tagged) {
		if (!isset($_POST['submit-action'])) return;
		// REDCap may serialize the native submission for a private-link redirect.
		if ($this->submitted_frame !== null) unset($_POST[self::CLIENT_KEY]);
		// REDCap omits the save hook when a Stop Action discards a fresh response.
		if (isset($_GET['__stopaction'], $_GET['__endsurvey']) && $this->discardsStoppedResponse($project)) {
			$this->consumeProof($store_key);
			return;
		}
		$this->accepted_submission_key = $store_key;
		$capture_field = $stored['capture_field'] ?? null;
		if ($capture_field !== null && isset($tagged[self::AT_SETUP][$capture_field], $stored['capture_response'])) {
			$this->pending_capture = [clone $project, $capture_field, $stored['capture_response']];
		}
	}

	private static function encodeJavascriptValue($value) {
		return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
	}

	private static function configurationAuditValue($params) {
		if ($params === '') $params = ['type' => 'math'];
		if (!is_array($params)) $params = json_decode($params, true);
		if (!is_array($params)) return '[invalid parameters]';
		// Custom responses can be access keys. Never expose them to project-log readers.
		if (isset($params['custom'])) {
			if (is_array($params['custom'])) {
				foreach ($params['custom'] as &$pair) {
					$pair = is_array($pair) ? array_merge($pair, ['response' => '[REDACTED]']) : '[invalid pair]';
				}
				unset($pair);
			}
			else $params['custom'] = '[invalid pairs]';
		}
		return json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	}

	private function getConfigurationEditError($project_id, $project) {
		if (!$this->framework->isAuthenticated() || !$this->framework->getUser()->hasDesignRights($project_id)) {
			return "Design rights are required to edit CAPTCHA settings.";
		}
		if (!$project->isDevelopment() && !($project->isProduction() && $project->isDraftMode())) {
			return "Enter editable draft mode before changing CAPTCHA settings in a production project.";
		}
		return null;
	}

	/**
	 * Validate parameters
	 * @param mixed $params 
	 * @param bool $set_defaults 
	 * @return array 
	 */
	public function validate_params($params, $set_defaults = false) {
		// A bare setup tag uses the default math CAPTCHA on the survey and in the editor.
		if ($params === "") $params = ["type" => "math"];
		if (is_string($params)) {
			$params = json_decode($params, true);
		}
		if (!is_array($params)) {
			$this->warnings[] = "Invalid nedCAPTCHA 2 parameters. Defaulting to a math CAPTCHA.";
			$params = [ "type" => "math" ];
		}
		$full = [
			"debug" => $this->getProjectSetting("debug") == true,
		];
		// angleVariation (none/slight/medium/strong, default medium)
		$full["angleVariation"] = $params["angleVariation"] ?? "medium";
		if (!in_array($full["angleVariation"], ["none", "slight", "medium", "strong"], true)) {
			$this->warnings[] = "Invalid 'angleVariation' parameter, defaulting to 'medium'.";
			$full["angleVariation"] = "medium";
		}
		foreach (['bgColor' => '#f3f3f3', 'textColor' => '#800000', 'noiseColor' => '#333333'] as $key => $default) {
			$full[$key] = Color::tryParse(array_key_exists($key, $params) ? $params[$key] : $default);
			if ($full[$key] === null) {
				$this->warnings[] = "Invalid '$key' color. Using $default.";
				$full[$key] = Color::Parse($default);
			}
		}
		// capture (boolean, default false)
		$full["capture"] = isset($params["capture"]) ? $params["capture"] === true : false;
		// caseInsensitive (boolean, default false)
		$full["caseInsensitive"] = isset($params["caseInsensitive"]) ? $params["caseInsensitive"] === true : false;
		// complexity (simple/complex, default simple)
		$full["complexity"] = $params["complexity"] ?? "simple";
		if (!isset($params["complexity"]) || !in_array($params["complexity"], ["simple", "complex"])) {
			if (isset($params["complexity"])) {
				$this->warnings[] = "Invalid 'complexity' parameter, defaulting to 'simple'.";
			}
			$full["complexity"] = "simple";
		}
		// custom (array)
		if (isset($params["custom"]) && !is_array($params["custom"])) {
			$this->warnings[] = "Invalid entry 'custom' parameter, defaulting to empty array.";
			$params["custom"] = [];
		}
		$custom = isset($params["custom"]) ? $params["custom"] : [];
		$full["custom"] = [];
		foreach (array_values($custom) as $index => $pair) {
			if (!is_string($pair['challenge'] ?? null) || trim($pair['challenge']) === ''
				|| !is_string($pair['response'] ?? null) || trim($pair['response']) === '') {
				$this->warnings[] = "Invalid custom challenge or response on line " . ($index + 1) . ".";
				continue;
			}
			$full['custom'][] = ['challenge' => $pair['challenge'], 'response' => $pair['response']];
		}
		// length (3-10, default 6)
		$full["length"] = min(self::IMAGE_MAX_LENGTH, max(intval($params["length"] ?? self::IMAGE_DEFAULT_LENGTH), self::IMAGE_MIN_LENGTH));
		// maxValue (positive int, default 10)
		$full["maxValue"] = max(intval($params["maxValue"] ?? 10), 1);
		// minValue (positive int, default 1)
		$full["minValue"] = max(1, intval($params["minValue"] ?? 1));
		if ($full["minValue"] > $full["maxValue"]) {
			$this->warnings[] = "Minimum operand value must not exceed the maximum. Defaulting to 1 through 10.";
			$full["minValue"] = 1;
			$full["maxValue"] = 10;
		}
		// noiseDensity (off/low/medium/high, default medium)
		$full["noiseDensity"] = $params["noiseDensity"] ?? "medium";
		if (!in_array($full["noiseDensity"], ["off", "low", "medium", "high"], true)) {
			$this->warnings[] = "Invalid 'noiseDensity' parameter, defaulting to 'medium'.";
			$full["noiseDensity"] = "medium";
		}
		// reuse (boolean, default false)
		$full["reuse"] = isset($params["reuse"]) ? $params["reuse"] === true : false;
		// sizeVariation (none/slight/medium/strong, default medium)
		$full["sizeVariation"] = $params["sizeVariation"] ?? "medium";
		if (!in_array($full["sizeVariation"], ["none", "slight", "medium", "strong"], true)) {
			$this->warnings[] = "Invalid 'sizeVariation' parameter, defaulting to 'medium'.";
			$full["sizeVariation"] = "medium";
		}
		// type (none/math/image/custom, default math)
		if (!isset($params["type"]) || !in_array($params["type"], ["none", "math", "image", "custom"], true)) {
			$params["type"] = "math";
			$this->warnings[] = "Missing or invalid type parameter. Defaulting to \"math\".";
		}
		$full["type"] = $params["type"];
		if ($full["type"] == "custom" && empty($full["custom"])) {
			// Default to "math" when there are no custom challenges/responses defined
			$params["type"] = "math";
			$full["type"] = "math";
			$this->warnings[] = "No custom challenge-response pairs defined. Defaulting to \"math\" CAPTCHA.";
		}
		// showAsText (boolean, default false)
		$full["showAsText"] = isset($params["showAsText"]) ? $params["showAsText"] === true : false;
		// Return validated / default parameters
		if ($set_defaults) {
			return $full;
		}
		else {
			foreach ($full as $key => $value) {
				if ($key == "debug" || isset($params[$key])) {
					$validated[$key] = $value;
				}
			}
			return $validated;
		}
	}

	private function areSolvedSessionsAllowed() {
		return $this->getProjectSetting("allow-sessions") == true;
	}

	private function getSolvedSessionTimeoutMinutes() {
		$value = trim("{$this->getProjectSetting("session-timeout-minutes")}");
		if ($value === "") return self::SESSION_DEFAULT_TIMEOUT_MINUTES;
		if (!preg_match('/^\d+$/', $value)) return self::SESSION_DEFAULT_TIMEOUT_MINUTES;
		$minutes = intval($value);
		if ($minutes === 0) return 0;
		return min($minutes, self::SESSION_HARD_MAX_MINUTES);
	}

	private function validateSolvedSession($project_id, $public_survey_hash) {
		if (!$this->areSolvedSessionsAllowed()) return false;

		$cookie_name = $this->getSolvedSessionCookieName($project_id);
		$raw_token = $_COOKIE[$cookie_name] ?? "";
		$token = $this->sanitizeSolvedSessionToken($raw_token);
		if ($token === null) {
			if ($raw_token !== "") $this->clearSolvedSessionCookie($project_id);
			return false;
		}

		$store_key = $this->getSolvedSessionStoreKey($project_id, $token);
		$result = $this->queryLogs("SELECT project_id, publicSurveyHash, createdAt, lastSeen, expiresAt WHERE message = ?", $store_key);
		$session = $result->fetch_assoc();
		if ($session == null) {
			$this->clearSolvedSessionCookie($project_id);
			return false;
		}

		$now = time();
		$created_at = intval($session["createdAt"] ?? 0);
		$last_seen = intval($session["lastSeen"] ?? 0);
		$expires_at = intval($session["expiresAt"] ?? 0);
		$is_valid =
			intval($session["project_id"] ?? 0) === intval($project_id) &&
			($session["publicSurveyHash"] ?? "") === $public_survey_hash &&
			$created_at > 0 &&
			$last_seen > 0 &&
			$expires_at > 0 &&
			$now <= $expires_at &&
			($now - $last_seen) <= self::SESSION_IDLE_MAX_MINUTES * 60 &&
			($now - $created_at) <= self::SESSION_HARD_MAX_MINUTES * 60;

		if (!$is_valid) {
			$this->framework->removeLogs("message = ?", $store_key);
			$this->clearSolvedSessionCookie($project_id);
			return false;
		}

		$session["lastSeen"] = $now;
		$this->framework->removeLogs("message = ?", $store_key);
		$this->framework->log($store_key, $session);
		return true;
	}

	private function createSolvedSession($project_id, $public_survey_hash) {
		if (!$this->areSolvedSessionsAllowed()) return;

		$token = bin2hex(random_bytes(32));
		$now = time();
		$timeout = $this->getSolvedSessionTimeoutMinutes();
		$expires_at = $now + (($timeout > 0 ? $timeout : self::SESSION_HARD_MAX_MINUTES) * 60);
		$expires_at = min($expires_at, $now + self::SESSION_HARD_MAX_MINUTES * 60);

		$store_key = $this->getSolvedSessionStoreKey($project_id, $token);
		$session = [
			"project_id" => intval($project_id),
			"publicSurveyHash" => $public_survey_hash,
			"createdAt" => $now,
			"lastSeen" => $now,
			"expiresAt" => $expires_at,
		];
		$this->framework->removeLogs("message = ?", $store_key);
		$this->framework->log($store_key, $session);
		$this->setSolvedSessionCookie($project_id, $token, $expires_at);
	}

	private function getSolvedSessionCookieName($project_id) {
		return self::SESSION_COOKIE_PREFIX . intval($project_id);
	}

	private function getSolvedSessionStoreKey($project_id, $token) {
		return self::SESSION_STORE_KEY . intval($project_id) . "_" . $token;
	}

	private function sanitizeSolvedSessionToken($token) {
		if (!is_string($token) || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) return null;
		return $token;
	}

	private function setSolvedSessionCookie($project_id, $token, $expires_at) {
		if (headers_sent()) return;
		$_COOKIE[$this->getSolvedSessionCookieName($project_id)] = $token;
		$this->setCookieCompat($this->getSolvedSessionCookieName($project_id), $token, $expires_at);
	}

	private function clearSolvedSessionCookie($project_id) {
		if (headers_sent()) return;
		unset($_COOKIE[$this->getSolvedSessionCookieName($project_id)]);
		$this->setCookieCompat($this->getSolvedSessionCookieName($project_id), "", time() - 3600);
	}

	private function setCookieCompat($name, $value, $expires_at) {
		$options = [
			"expires" => $expires_at,
			"path" => $this->getSolvedSessionCookiePath(),
			"secure" => $this->isHttpsRequest(),
			"httponly" => true,
			"samesite" => "Lax",
		];
		if (PHP_VERSION_ID >= 70300) {
			setcookie($name, $value, $options);
		}
		else {
			setcookie($name, $value, $options["expires"], $options["path"] . "; SameSite=Lax", "", $options["secure"], $options["httponly"]);
		}
	}

	private function getSolvedSessionCookiePath() {
		$path = defined("APP_PATH_SURVEY") ? parse_url(APP_PATH_SURVEY, PHP_URL_PATH) : "/";
		if (!is_string($path) || $path === "") return "/";
		if ($path[0] !== "/") $path = "/$path";
		return rtrim($path, "/") . "/";
	}

	private function isHttpsRequest() {
		return (!empty($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] !== "off") ||
			(($_SERVER["HTTP_X_FORWARDED_PROTO"] ?? "") === "https");
	}

	private function inject_online_designer($project_id) {
		if ($this->getConfigurationEditError($project_id, new \Project($project_id)) !== null) return;
		$ih = InjectionHelper::init($this);
		$ih->css("css/nedCAPTCHA2.css");
		$ih->js("js/nedCAPTCHA2.js");
		$this->framework->initializeJavascriptModuleObject();
		$jsmo = $this->framework->getJavascriptModuleObjectName();
		$config = [
			"debug" => $this->getProjectSetting("debug") == true,
			"version" => $this->VERSION,
			"linkTitle" => "Edit CAPTCHA settings",
			"updateLabel" => "Update"
		];
		print \RCView::script("DE_RUB_SEG_nedCAPTCHA2.init(".
			json_encode($config).", $jsmo);");
	}

	#endregion
}

spl_autoload_register(function ($class) {
	$prefix = __NAMESPACE__ . "\\";
	$prefix_length = strlen($prefix);

	if (strncmp($prefix, $class, $prefix_length) !== 0) {
		return;
	}

	$relative_class = substr($class, $prefix_length);
	$file = __DIR__ . "/classes/" . str_replace("\\", DIRECTORY_SEPARATOR, $relative_class) . ".php";

	if (is_file($file)) {
		require_once $file;
	}
});
