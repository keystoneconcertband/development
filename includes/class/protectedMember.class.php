<?php
// This class is for methods which must be protected, so use must have a valid session to run these queries
// member is its parent
require_once "member.class.php";
require_once "exchangeContactService.class.php";
	
class ProtectedMember {
	private $db;
	private $kcb;
	private $exchangeContactService;
	
	/* PUBLIC FUNCTIONS */
	public function __construct(bool $authReq = true, ?KcbBase $kcb = null, ?MemberDB $db = null, ?ExchangeContactService $exchangeContactService = null) {
		if ($authReq) {
			new Member(true);
		}
		$this->setKcb($kcb ?? new KcbBase($authReq));
		$this->setDB($db ?? new MemberDB());
		if ($exchangeContactService !== null) {
			$this->exchangeContactService = $exchangeContactService;
		}
	}
	
	// Gets the current member by email
	public function getMember($email) {
		if(isset($_SESSION['email']) && $_SESSION['email'] !== '') {
			return $this->getDb()->getMember($email);
		}
		else {
			return "Access Denied";
		}
	}
	
	// Gets the current member by uid
	public function getMemberRecord($uid) {
		if(isset($_SESSION['email']) && $_SESSION['email'] !== '') {
			return $this->getDb()->getMemberRecord($uid);
		}
		else {
			return "Access Denied";
		}
	}
	
	// Gets all the email addresses for the user
	public function getEmailAddresses($uid) {
		if(isset($_SESSION['email']) && $_SESSION['email'] !== '') {
			return $this->getDb()->getEmailAddresses($uid);
		}
		else {
			return "Access Denied";
		}
	}
	
	// Gets all the instruments for the user
	public function getMemberInstruments($uid) {
		if(isset($_SESSION['email']) && $_SESSION['email'] !== '') {
			return $this->getDb()->getMemberInstruments($uid);
		}
		else {
			return "Access Denied";
		}
	}
	
	// Gets the current active members
	public function getActiveMembers() {
		if(isset($_SESSION['email']) && $_SESSION['email'] !== '') {
			return $this->getDb()->getActiveMembers();
		}
		else {
			return "Access Denied";
		}
	}
	
	// Gets the current active members
	public function getInactiveMembers() {
		if ($this->validAdmin()) {
			return $this->getDb()->getInactiveMembers();
		}
		else {
			return "Access Denied";
		}
	}
	
	// Gets the current active members
	public function getPendingMembers() {
		if(isset($_SESSION['email']) && $_SESSION['email'] !== '') {
			return $this->getDb()->getPendingMembers();
		}
		else {
			return "Access Denied";
		}
	}
	
	public function addMember($mbrArray) {
		if ($this->validAdmin()) {
			$retValue = "success";
			$updateUser = $_SESSION["email"];
			$instrument = $mbrArray['instrument'] ?? "";
			$email = $this->normalizeEmailList($mbrArray['email'] ?? []);

			$conflictError = $this->rejectConflictingEmail($email, 0, 'add', $updateUser);
			if ($conflictError !== null) {
				return $conflictError;
			}

			try {
				$this->getDb()->beginTransaction();
				$emailChanges = ['added' => [], 'removed' => []];
				
				$uid = $this->getDb()->insertMember($mbrArray, $updateUser);
				
				if($uid !== 0) {
					if($this->upsertAddress($uid, $mbrArray, $updateUser)) {
						if($this->updateEmails($uid, $email, true, false, $emailChanges, false)) {
							if($this->updateInstruments($uid, $instrument)) {
								$this->getDb()->executeTransaction();
								MemberDB::clearPublicMembersCache();
								$this->getKcb()->logNotice("New band member profile created", ['uid' => $uid, 'user' => $updateUser]);
								$this->getExchangeContactService()->syncOrNotifyWebmaster(
									$uid,
									$emailChanges['added'],
									[],
									$mbrArray['firstName'] ?? '',
									$mbrArray['lastName'] ?? '',
									$updateUser
								);
								$this->sendAddedMemberWelcomeEmail(
									$uid,
									$mbrArray,
									$emailChanges['added'],
									$instrument,
									$updateUser
								);
							}
							else {
								$this->getDb()->rollBackTransaction();
								$retValue = "add_instrument_error";								
								$this->getKcb()->logError("Failed to add instruments for member", ['uid' => $uid]);
							}
						}
						else {
							$this->getDb()->rollBackTransaction();
							$retValue = "add_email_error";
							$this->getKcb()->logError("Failed to add email for member", ['uid' => $uid]);
						}
					}
					else {
						$this->getDb()->rollBackTransaction();
						$retValue = "add_address_error";
						$this->getKcb()->logError("Failed to add address for member", ['uid' => $uid]);
					}
				}
				else {
					$this->getDb()->rollBackTransaction();
					$retValue = "add_member_error";
					$this->getKcb()->logError("Failed to insert member base record");
				}
			}
			catch(Exception $e) {
				$this->getKcb()->logError("Exception while adding member", ['exception' => $e]);
				$this->getDb()->rollBackTransaction();
				$retValue = "db_error";
			}
			
			return $retValue;
		}
		else {
			return "Access Denied";
		}
	}
	
	// Update members
	public function updateMember($uid, $mbrArray) {
		if(isset($_SESSION['email']) && $_SESSION['email'] !== '') {
			$retValue = "success";
			$updateUser = $_SESSION["email"];
			$instrument = $mbrArray['instrument'] ?? "";
			$email = $this->normalizeEmailList($mbrArray['email'] ?? []);

			$conflictError = $this->rejectConflictingEmail($email, (int)$uid, 'update', $updateUser);
			if ($conflictError !== null) {
				return $conflictError;
			}
			
			try {
				$this->getDb()->beginTransaction();
				$emailChanges = ['added' => [], 'removed' => []];
								
				if($this->getDb()->updateMember($uid, $mbrArray, $updateUser)) {
					if($this->upsertAddress($uid, $mbrArray, $updateUser)) {
						if($this->updateEmails($uid, $email, true, false, $emailChanges, false)) {
							if($this->updateInstruments($uid, $instrument)) {
								$this->getDb()->executeTransaction();
								MemberDB::clearPublicMembersCache();
								$this->getKcb()->logNotice("Band member profile updated", ['uid' => $uid, 'user' => $updateUser]);
								$memberRecord = $this->getDb()->getMemberRecord($uid);
								if (ExchangeContactService::isMemberActive($memberRecord)
									&& (!empty($emailChanges['added']) || !empty($emailChanges['removed']))) {
									$this->getExchangeContactService()->syncOrNotifyWebmaster(
										$uid,
										$emailChanges['added'],
										$emailChanges['removed'],
										$memberRecord['firstName'] ?? ($mbrArray['firstName'] ?? ''),
										$memberRecord['lastName'] ?? ($mbrArray['lastName'] ?? ''),
										$updateUser
									);
								}
							}
							else {
								$this->getDb()->rollBackTransaction();
								$retValue = "update_instrument_error";								
								$this->getKcb()->logError("Failed to update instruments for member", ['uid' => $uid]);
							}
						}
						else {
							$this->getDb()->rollBackTransaction();
							$retValue = "update_email_error";
							$this->getKcb()->logError("Failed to update email for member", ['uid' => $uid]);
						}
					}
					else {
						$this->getDb()->rollBackTransaction();
						$retValue = "update_address_error";
						$this->getKcb()->logError("Failed to update address for member", ['uid' => $uid]);
					}
				}
				else {
					$this->getDb()->rollBackTransaction();
					$retValue = "update_member_error";
					$this->getKcb()->logError("Failed to update base member record", ['uid' => $uid]);
				}
			}
			catch(Exception $e) {
				$this->getKcb()->logError("Exception while updating member", ['exception' => $e, 'uid' => $uid]);
				$this->getDb()->rollBackTransaction();
				$retValue = "db_error";
			}
			
			return $retValue;
		}
		else {
			return "Access Denied";
		}
	}
		
	public function removeMember($uid, $deleteEmailAddress) {
		if ($this->validAdmin()) {
			$retValue = "success";
			$updateUser = $_SESSION["email"];
			$memberRecord = $this->getDb()->getMemberRecord($uid);
			$wasActive = ExchangeContactService::isMemberActive($memberRecord);
			$activeEmails = $wasActive ? $this->getDb()->getActiveEmailList($uid) : [];
			
			try {
				$this->getDb()->beginTransaction();
				$emailChanges = ['added' => [], 'removed' => []];
				
				if($this->getDb()->removeMember($uid, $updateUser)) {
					if($this->updateEmails($uid, array(), $deleteEmailAddress, false, $emailChanges, false)) {
						$this->getDb()->executeTransaction();
						MemberDB::clearPublicMembersCache();
						$emailsToSync = $wasActive ? $activeEmails : [];
						if (!empty($emailsToSync)) {
							$this->getExchangeContactService()->syncOrNotifyWebmaster(
								$uid,
								[],
								$emailsToSync,
								$memberRecord['firstName'] ?? '',
								$memberRecord['lastName'] ?? '',
								$updateUser
							);
						}
					}
					else {
						$this->getDb()->rollBackTransaction();
						$retValue = "remove_email_error";
					}
				}
				else {
					$this->getDb()->rollBackTransaction();
					$retValue = "remove_member_error";
				}
			}
			catch(Exception $e) {
				$this->getKcb()->logMessage($e->getMessage());
				$this->getDb()->rollBackTransaction();
				$retValue = "db_error";
			}
			
			return $retValue;
		}
		else {
			return "Access Denied";
		}
	}
	
	public function reactivateMember($uid, $mbrArray) {
		$updateUser = $_SESSION["email"];
		$email = $this->normalizeEmailList($mbrArray['email'] ?? []);

		$conflictError = $this->rejectConflictingEmail($email, (int)$uid, 'reactivate', $updateUser);
		if ($conflictError !== null) {
			return $conflictError;
		}

		$retVal = $this->getDb()->reactivateMember($uid, $mbrArray, $updateUser);
		
		if($retVal) {
			MemberDB::clearPublicMembersCache();
			$memberRecord = $this->getDb()->getMemberRecord($uid);
			$emailsToSync = $this->getDb()->getActiveEmailList($uid);
			if (!empty($emailsToSync)) {
				$this->getExchangeContactService()->syncOrNotifyWebmaster(
					$uid,
					$emailsToSync,
					[],
					$memberRecord['firstName'] ?? ($mbrArray['firstName'] ?? ''),
					$memberRecord['lastName'] ?? ($mbrArray['lastName'] ?? ''),
					$updateUser
				);
			}
			return "success";
		}
		else {
			return "reactivate_member_error";
		}
	}
	
	/* PRIVATE FUNCTIONS */
	private function validAdmin()
	{
		$validSession = false;
		if (isset($_SESSION['accountType']) && $_SESSION['accountType'] !== "") {
			if($_SESSION['accountType'] === 1 || $_SESSION['accountType'] === 2) {
				$validSession = true;
			}
		}

		return $validSession;
	}
	
	// Determines whether to add or update an email address
	private function upsertAddress($uid, $mbrArray, $updateUser) {
		// check whether address exists
		$mbrAddressCount = $this->getDb()->getMemberAddressCount($uid);
		$upsertValue = false;
		
		if($mbrAddressCount > 0) {
			$upsertValue = $this->getDb()->updateAddress($uid, $mbrArray, $updateUser);
		}
		else {
			$upsertValue = $this->getDb()->insertAddress($uid, $mbrArray, $updateUser);
		}
		
		return $upsertValue;
	}
	
	// TEST PENDING MEMBERS
	private function updateEmails($uid, $emailArray, $delEmail, $pendingUser, &$emailChanges = null, $sendNotificationEmails = true) {
		$result = true;
		$emailChanges = ['added' => [], 'removed' => []];
		$emails = $this->getDb()->getEmailAddresses($uid);

		// Convert array of arrays to single array this can handle	
		$currEmails = array();
		foreach((array)$emails as $email) {
			$addr = trim((string)($email['email_address'] ?? ''));
			if($addr !== '') {
				$currEmails[] = $addr;
			}
		}
		
		$newEmails = $this->normalizeEmailList($emailArray);
		foreach($newEmails as $value) {
			// Whatever is passed in for pending users needs to be added to the email list.
			// Otherwise if the user changed nothing, it wouldn't be added since it was already in the 
			// database from their initial inquiry.					
			if($pendingUser) {
				$emailChanges['added'][] = $value;
				if($sendNotificationEmails) {
					try {
						$this->kcb->sendEmail("webmaster@keystoneconcertband.com", "Add email: " . $value, "KCB Email Update [Pending]");
					}
					catch(Exception $e) {
						$this->getKcb()->logMessage($e->getMessage());
						return false;
					}
				}
			}
		}

		// No need to run if we had a failure above...
		if($result) {
			// Populate arrays with differences
			$emailsToAdd = array_diff($newEmails, $currEmails);
			$emailsToDel = array_diff($currEmails, $newEmails);
				
			foreach ($emailsToAdd as $value) {
				if($value !== "") {					
					try {
						// Pending users were added above, so no need to re-add again.
						if(!$pendingUser) {
							$emailChanges['added'][] = $value;
							if($sendNotificationEmails) {
								$this->kcb->sendEmail('webmaster@keystoneconcertband.com','Add email: ' . $value, 'KCB Email Update [Add]');
							}
						}
						$result = $this->getDb()->addEmail($value, $uid, $_SESSION["email"]);						
					}
					catch(Exception $e) {
						$this->getKcb()->logMessage($e->getMessage());
						return false;
					}
				}
			}
		}

		// No need to run if we had a failure above...
		if($result) {
			foreach ($emailsToDel as $value) {
				if($value !== "") {			            
					try {							
						if($delEmail) {
							$result = $this->getDb()->delEmail($value, $uid);
						}
						else {
							$result = $this->getDb()->deactivateEmail($value, $uid, $_SESSION["email"]);
						}

						$emailChanges['removed'][] = $value;
						if($sendNotificationEmails) {
							$this->kcb->sendEmail("webmaster@keystoneconcertband.com", "Remove email: " . $value, "KCB Email Update [Remove]");
						}
					}
					catch(Exception $e) {
						$this->getKcb()->logMessage($e->getMessage());
						return false;
					}
				}
			}
		}
		
		return $result;
	}
	
	private function updateInstruments($uid, $instrumentArray) {
		$result = true;					
		$instruments = $this->getDb()->getMemberInstruments($uid);
				
		// Convert array of arrays to single array this can handle	
		$currInstruments = array();
		foreach((array)$instruments as $instr) {
			if($instr['instrument'] !== '') {
				$currInstruments[] = $instr['instrument'];
			}
		}
		
		$newInstruments = array();
		foreach((array)$instrumentArray as $instr) {
			if($instr !== '') {				
				$newInstruments[] = $instr;
			}
		}
					
		// Populate arrays with differences
		$instrumentsToAdd = array_diff($newInstruments, $currInstruments);
		$instrumentsToDel = array_diff($currInstruments, $newInstruments);
			
		foreach ($instrumentsToAdd as $value) {
			if($value !== "") {
				try {
					$result = $this->getDb()->addInstrument($value, $uid, $_SESSION["email"]);						
				}
				catch(Exception $e) {
					$this->getKcb()->logMessage($e->getMessage());
					$result = false;
				}
			}
		}
		
		// No need to run if we had a failure above...
		if($result) {
			foreach ($instrumentsToDel as $value) {
				if($value !== "") {
					try {
						$result = $this->getDb()->delInstrument($value, $uid);	
					}
					catch(Exception $e) {
						$this->getKcb()->logMessage($e->getMessage());
						$result = false;
					}
				}
			}
		}
		
		return $result;
	}
	
	/**
	 * Normalizes and case-insensitively deduplicates a list of email addresses.
	 *
	 * @param mixed $rawEmails
	 * @return array<int, string>
	 */
	private function normalizeEmailList($rawEmails) {
		$deduped = [];
		foreach ((array)$rawEmails as $rawEmail) {
			$email = trim((string)$rawEmail);
			if ($email !== '') {
				$lower = strtolower($email);
				if (!isset($deduped[$lower])) {
					$deduped[$lower] = $email;
				}
			}
		}
		return array_values($deduped);
	}

	/**
	 * Checks for any email already belonging to another member, logs a warning, and returns an error message.
	 *
	 * @param array<int, string> $emails
	 * @param int $excludeUid
	 * @param string $action
	 * @param string $actor
	 * @return string|null
	 */
	private function rejectConflictingEmail(array $emails, int $excludeUid, string $action, string $actor) {
		foreach ($emails as $emailAddr) {
			if ($this->getDb()->emailBelongsToOtherMember($emailAddr, $excludeUid)) {
				$this->getKcb()->logWarning("Member {$action} rejected due to duplicate email", [
					'uid'   => $excludeUid,
					'email' => $emailAddr,
					'user'  => $actor,
				]);
				return 'The email address "' . $emailAddr . '" is already associated with another member account.';
			}
		}
		return null;
	}

	private function getDb() {
		return $this->db;
	}
	
	private function setDb($db) {
		$this->db = $db;
	}
	private function getKcb() {
		return $this->kcb;
	}
	
	private function setKcb($kcb) {
		$this->kcb = $kcb;
	}

	private function getExchangeContactService() {
		if ($this->exchangeContactService === null) {
			$this->exchangeContactService = new ExchangeContactService($this->getKcb(), $this->getDb());
		}
		return $this->exchangeContactService;
	}

	private function sendAddedMemberWelcomeEmail($uid, array $mbrArray, array $addedEmails, $rawInstruments, $addedByEmail) {
		$validEmails = array_values(array_filter(array_map(function ($email) {
			return trim((string)$email);
		}, $addedEmails), function ($email) {
			return $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
		}));

		if (empty($validEmails)) {
			return false;
		}

		$firstNameRaw = trim((string)($mbrArray['firstName'] ?? ''));
		$lastNameRaw = trim((string)($mbrArray['lastName'] ?? ''));
		$fullNameRaw = trim($firstNameRaw . ' ' . $lastNameRaw);
		$firstName = htmlspecialchars($firstNameRaw !== '' ? $firstNameRaw : 'Musician', ENT_QUOTES, 'UTF-8');
		$fullName = htmlspecialchars($fullNameRaw !== '' ? $fullNameRaw : ('Member #' . (int)$uid), ENT_QUOTES, 'UTF-8');

		$baseUrl = KcbBase::getSiteBaseUrl();
		$loginUrl = htmlspecialchars($baseUrl . '/members/reauth.php', ENT_QUOTES, 'UTF-8');
		$myInfoUrl = htmlspecialchars($baseUrl . '/members/myInfo.php', ENT_QUOTES, 'UTF-8');
		$siteGuideHtml = KcbBase::buildBandSiteOverviewHtml($baseUrl);

		$instrumentLabels = [];
		$instrumentMap = $this->getDb()->getInstrumentDisplayMap();
		foreach ((array)$rawInstruments as $code) {
			$code = trim((string)$code);
			if ($code !== '') {
				$instrumentLabels[] = $instrumentMap[$code] ?? $code;
			}
		}

		$emailHtml = implode(', ', array_map(function ($addr) {
			$safe = htmlspecialchars($addr, ENT_QUOTES, 'UTF-8');
			return "<a href='mailto:{$safe}' style='color:#008cba;text-decoration:none;'>{$safe}</a>";
		}, $validEmails));

		$phoneDigits = preg_replace('/\D/', '', (string)($mbrArray['text'] ?? ''));
		if (strlen($phoneDigits) === 11 && $phoneDigits[0] === '1') {
			$phoneDigits = substr($phoneDigits, 1);
		}
		$phoneDisplay = strlen($phoneDigits) === 10
			? '(' . substr($phoneDigits, 0, 3) . ') ' . substr($phoneDigits, 3, 3) . '-' . substr($phoneDigits, 6, 4)
			: trim((string)($mbrArray['text'] ?? ''));
		$phoneHtml = $phoneDisplay !== ''
			? htmlspecialchars($phoneDisplay, ENT_QUOTES, 'UTF-8')
			: '<em>Not provided</em>';

		$instrHtml = !empty($instrumentLabels)
			? htmlspecialchars(implode(', ', $instrumentLabels), ENT_QUOTES, 'UTF-8')
			: '<em>Not specified</em>';

		$subject = 'Welcome to Keystone Concert Band - Your Member Account Has Been Added';
		$body = "<p>Hi <strong>{$firstName}</strong>,</p>"
			. "<p>Welcome to the Keystone Concert Band! An officer has added you as an active member on the Keystone Concert Band website.</p>"
			. "<p>You now have full access to the Member Area, where you can review your profile details, browse the music library, and view the member directory.</p>"
			. "<p style='margin: 20px 0;'>"
			. "<a href='{$loginUrl}' style='display:inline-block;padding:12px 22px;background-color:#008cba;color:#ffffff;text-decoration:none;border-radius:4px;font-weight:bold;'>Sign In to Member Area</a>"
			. "</p>"
			. "<div style='margin:18px 0;padding:14px 18px;background-color:#ffffff;border:1px solid #dee2e6;border-radius:4px;font-family:Arial,sans-serif;font-size:14px;line-height:1.6;'>"
			. "<div style='font-weight:bold;color:#333;margin-bottom:6px;'>Account Summary on File</div>"
			. "<div><strong>Name:</strong> {$fullName}</div>"
			. "<div><strong>Email(s):</strong> {$emailHtml}</div>"
			. "<div><strong>Cell Phone:</strong> {$phoneHtml}</div>"
			. "<div><strong>Instrument(s):</strong> {$instrHtml}</div>"
			. "<div style='margin-top:8px;font-size:13px;color:#666;'>Need to make a change? Visit <a href='{$myInfoUrl}'>My Info</a> after signing in to update your contact details, address, emergency contact, or roster display preference anytime.</div>"
			. "</div>"
			. $siteGuideHtml
			. "<p>Thanks,<br>Keystone Concert Band</p>";

		$ccAddresses = array_values(array_filter([
			KcbBase::getWebmasterEmail(),
			KcbBase::getBandDirectorEmail(),
		]));

		$sent = $this->getKcb()->sendEmail($validEmails, $body, $subject, true, $ccAddresses);
		if (!$sent) {
			$this->getKcb()->logError("New member account created, but welcome email failed to send", [
				'uid'   => $uid,
				'to'    => $validEmails,
				'cc'    => $ccAddresses,
				'actor' => $addedByEmail,
			]);
		}

		return $sent;
	}
}
?>
