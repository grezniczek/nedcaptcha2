<?php namespace DE\RUB\SEG\NEDCaptcha2ExternalModule;

/** Browser ownership for a challenge rendered in an HTTPS iframe. */
class EmbeddedChallenge {
	private const COOKIE_PREFIX = '__Host-nedcaptcha2-';

	public static function isKey($key) {
		return is_string($key) && preg_match('/^f-[0-9a-f]{32}$/D', $key) === 1;
	}

	public static function issue($key, $lifetime) {
		$secret = bin2hex(random_bytes(32));
		self::setCookie($key, $secret, $lifetime);
		return ['frame_owner' => hash('sha256', $secret), 'frame_issued' => time()];
	}

	public static function setCookie($key, $secret, $lifetime) {
		// One host-only cookie per challenge also isolates tabs opened concurrently.
		// PHP versions supported by the EM do not all accept a partitioned setcookie() option.
		header('Set-Cookie: ' . self::COOKIE_PREFIX . $key . '=' . $secret
			. "; Path=/; Max-Age=$lifetime; Secure; HttpOnly; SameSite=None; Partitioned", false);
	}

	public static function load($framework, $project_id, $key, $store_key, $fields, $session_owned) {
		$secret = $_COOKIE[self::COOKIE_PREFIX . $key] ?? null;
		$has_cookie = is_string($secret) && preg_match('/^[0-9a-f]{64}$/D', $secret);
		if (!$has_cookie && !$session_owned) return null;

		// Concurrent iframe requests can have different PHP sessions. Serialize verification
		// through REDCap's save hook (or native validation redisplay) on the primary DB.
		$lock = hash('sha256', "nedcaptcha2:$project_id:$store_key");
		try {
			$result = db_query('SELECT GET_LOCK(?, 5) AS acquired', [$lock], null, MYSQLI_STORE_RESULT, true);
			if (!$result || (int)($result->fetch_assoc()['acquired'] ?? 0) !== 1) {
				self::retryLater();
			}
			register_shutdown_function(static function() use ($lock) {
				db_query('SELECT RELEASE_LOCK(?)', [$lock], null, MYSQLI_STORE_RESULT, true);
			});
			$sql = $framework->getQueryLogsSql("SELECT $fields, frame_owner, frame_issued WHERE project_id = ? AND message = ?");
			$result = db_query($sql, [$project_id, $store_key], null, MYSQLI_STORE_RESULT, true);
			if (!$result) self::retryLater();
			$row = $result->fetch_assoc();
			$cutoff = time() - NEDCaptcha2ExternalModule::CAPTCHA_EXPIRATION * 60;
			if ($row && (int)$row['frame_issued'] >= $cutoff &&
				($session_owned || ($has_cookie && hash_equals((string)$row['frame_owner'], hash('sha256', $secret))))) {
				return $row;
			}
			return null;
		}
		catch (\Throwable $error) {
			// A hook exception can be caught by the EM framework. Stop the unverified POST here.
			self::retryLater();
		}
	}

	private static function retryLater() {
		http_response_code(503);
		header('Retry-After: 5');
		exit('The survey is temporarily unavailable. Please retry your submission in a moment.');
	}
}
