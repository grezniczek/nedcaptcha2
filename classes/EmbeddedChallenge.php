<?php namespace DE\RUB\SEG\NEDCaptcha2ExternalModule;

/** Optional cookie-free proof for a challenge rendered inside an iframe. */
class EmbeddedChallenge {

	/** Check the format of a proof received in the form POST. */
	public static function isProof($proof) {
		return is_string($proof) && preg_match('/^[0-9a-f]{64}$/D', $proof) === 1;
	}

	/** Compare a submitted secret to the digest originally issued for this challenge. */
	public static function matches($proof, $row, $cutoff) {
		return isset($row['frame_digest'], $row['frame_issued'])
			&& (int)$row['frame_issued'] >= $cutoff
			&& hash_equals($row['frame_digest'], hash('sha256', $proof));
	}

	/** Lock the challenge until the request finishes, including any native survey save. */
	public static function load($framework, $project_id, $store_key, $fields) {
		// Native survey requests can share the same challenge, so they also take this lock.
		$lock = hash('sha256', "nedcaptcha2:$project_id:$store_key");
		try {
			$result = db_query('SELECT GET_LOCK(?, 5) AS acquired', [$lock], null, MYSQLI_STORE_RESULT, true);
			if (!$result || (int)($result->fetch_assoc()['acquired'] ?? 0) !== 1) {
				self::retryLater();
			}
			register_shutdown_function(static function() use ($lock) {
				db_query('SELECT RELEASE_LOCK(?)', [$lock], null, MYSQLI_STORE_RESULT, true);
			});
			$sql = $framework->getQueryLogsSql("SELECT $fields, frame_digest, frame_issued WHERE project_id = ? AND message = ?");
			$result = db_query($sql, [$project_id, $store_key], null, MYSQLI_STORE_RESULT, true);
			if (!$result) self::retryLater();
			return $result->fetch_assoc();
		}
		catch (\Throwable $error) {
			// A hook exception can be caught by the EM framework. Stop the unverified POST here.
			self::retryLater();
		}
	}

	/** Keep an unverified submission out of the survey when the proof cannot be loaded safely. */
	private static function retryLater() {
		http_response_code(503);
		header('Retry-After: 5');
		exit('The survey is temporarily unavailable. Please retry your submission in a moment.');
	}
}
