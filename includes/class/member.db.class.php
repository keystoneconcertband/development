<?php
require_once "db.class.php";

class MemberDB
{
   private $db;
   private static $onboardingSchemaReady = null;
   private const ONBOARDING_SCHEMA_CACHE_KEY = 'kcb_pending_onboarding_schema_v1';

    /* PUBLIC FUNCTIONS */
    public function __construct(?DB $db = null)
    {
        $this->setDB($db ?? new DB());
    }

    /**
     * Ensures onboarding columns/indexes exist on kcb_members.
     * Cached in-memory and in APCu to avoid repeated INFORMATION_SCHEMA checks.
     *
     * @return bool
     */
    public function ensurePendingOnboardingSchema()
    {
        if (self::$onboardingSchemaReady === true) {
            return true;
        }

        $cached = self::getPublicCache(self::ONBOARDING_SCHEMA_CACHE_KEY, $cacheHit);
        if ($cacheHit && $cached === true) {
            self::$onboardingSchemaReady = true;
            return true;
        }

        $columnDefinitions = [
            'pending_info' => "ALTER TABLE `kcb_members` ADD COLUMN `pending_info` TINYINT(1) NOT NULL DEFAULT 0 AFTER `accountType`",
            'activation_token' => "ALTER TABLE `kcb_members` ADD COLUMN `activation_token` VARCHAR(64) NULL DEFAULT NULL AFTER `pending_info`",
            'activated_dt_tm' => "ALTER TABLE `kcb_members` ADD COLUMN `activated_dt_tm` DATETIME NULL DEFAULT NULL AFTER `activation_token`",
            'info_completed_dt_tm' => "ALTER TABLE `kcb_members` ADD COLUMN `info_completed_dt_tm` DATETIME NULL DEFAULT NULL AFTER `activated_dt_tm`",
            'reminder_count' => "ALTER TABLE `kcb_members` ADD COLUMN `reminder_count` INT NOT NULL DEFAULT 0 AFTER `info_completed_dt_tm`",
            'last_reminder_dt_tm' => "ALTER TABLE `kcb_members` ADD COLUMN `last_reminder_dt_tm` DATETIME NULL DEFAULT NULL AFTER `reminder_count`",
        ];

        $allReady = true;
        foreach ($columnDefinitions as $col => $ddl) {
            if (!$this->getDb()->hasColumn('kcb_members', $col)) {
                if (!$this->getDb()->tryExec($ddl)) {
                    $allReady = false;
                }
            }
        }

        if ($allReady) {
            if (!$this->getDb()->hasIndex('kcb_members', 'idx_kcb_members_activation_token')) {
                $this->getDb()->tryExec("ALTER TABLE `kcb_members` ADD INDEX `idx_kcb_members_activation_token` (`activation_token`)");
            }
            if (!$this->getDb()->hasIndex('kcb_members', 'idx_kcb_members_pending_info')) {
                $this->getDb()->tryExec("ALTER TABLE `kcb_members` ADD INDEX `idx_kcb_members_pending_info` (`pending_info`, `disabled`, `accountType`)");
            }

            self::$onboardingSchemaReady = true;
            self::setPublicCache(self::ONBOARDING_SCHEMA_CACHE_KEY, true, 3600);
            return true;
        }

        self::$onboardingSchemaReady = false;
        return false;
    }

    /* Transactions */
    public function beginTransaction()
    {
        $this->getDb()->beginTransaction();
    }

    public function executeTransaction()
    {
        $this->getDb()->executeTransaction();
    }

    public function rollBackTransaction()
    {
        $this->getDb()->rollBack();
    }

    /* SELECT ONLY QUERIES */

    // Gets the members by instrument
    public function getMembers($instrument)
    {
        $cacheKey = 'kcb_public_members_' . rawurlencode($instrument);
        $cached = self::getPublicCache($cacheKey, $cacheHit);
        if ($cacheHit) {
            return $cached;
        }

        $pendingFilter = $this->ensurePendingOnboardingSchema() ? " AND m.pending_info = 0" : "";
        $this->getDb()->bind("instrument", $instrument);
        $members = $this->getDb()->query("SELECT firstName, lastName, displayFullName
                                          FROM kcb_members m
                                          JOIN kcb_instrument i ON m.UID = i.member_uid
                                          WHERE i.instrument = :instrument
                                            AND m.disabled = 0
                                            AND m.accountType <> 3{$pendingFilter}
                                          ORDER BY lastName, firstName");
        self::setPublicCache($cacheKey, $members, 3600);
        return $members;
    }

    public static function clearPublicMembersCache()
    {
        foreach (array('baritone', 'bassClarinet', 'bassoon', 'clarinet', 'flute', 'frenchHorn', 'oboe', 'percussion', 'saxophone', 'trombone', 'trumpet', 'tuba') as $instrument) {
            $key = 'kcb_public_members_' . rawurlencode($instrument);
            if (function_exists('apcu_delete') && apcu_enabled()) {
                apcu_delete($key);
            }
        }
    }

    private static function getPublicCache($key, &$cacheHit)
    {
        $cacheHit = false;
        if (!function_exists('apcu_fetch') || !apcu_enabled()) {
            return null;
        }

        return apcu_fetch($key, $cacheHit);
    }

    private static function setPublicCache($key, $value, $ttl)
    {
        if (function_exists('apcu_store') && apcu_enabled()) {
            apcu_store($key, $value, $ttl);
        }
    }

    // Gets the member information by email address
    public function getMember($email)
    {
        $pendingCol = $this->ensurePendingOnboardingSchema() ? "m.pending_info" : "0 AS pending_info";
        $this->getDb()->bind("email", $email);
        return $this->getDb()->row("SELECT m.UID, m.accountType, {$pendingCol}, m.office, m.firstName, m.lastName,
                                           m.`text`, m.displayFullName,
                                           m.lastLogon, m.logonCount, m.disabled_dt_tm, m.disabled,
                                           a.address1, a.address2, a.city, a.state, a.zip
                                    FROM kcb_members m
                                    INNER JOIN kcb_email_address e ON e.member_uid=m.uid
                                    LEFT OUTER JOIN kcb_address a ON a.member_uid=m.uid
                                    WHERE e.email_address = :email");
    }

    // Gets member record by Member UID
    public function getMemberRecord($uid)
    {
        $hasOnboarding = $this->ensurePendingOnboardingSchema();
        $extraCols = $hasOnboarding
            ? ", m.accountType, m.pending_info, m.activation_token, m.activated_dt_tm, m.info_completed_dt_tm, m.reminder_count, m.last_reminder_dt_tm, m.disabled"
            : ", m.accountType, 0 AS pending_info, NULL AS activation_token, NULL AS activated_dt_tm, NULL AS info_completed_dt_tm, 0 AS reminder_count, NULL AS last_reminder_dt_tm, m.disabled";
        $extraGroupBy = $hasOnboarding
            ? ", m.accountType, m.pending_info, m.activation_token, m.activated_dt_tm, m.info_completed_dt_tm, m.reminder_count, m.last_reminder_dt_tm, m.disabled"
            : ", m.accountType, m.disabled";

        $this->getDb()->bind("uid", $uid);
        return $this->getDb()->row("SELECT m.uid, m.lastName, m.firstName,
                                        GROUP_CONCAT(DISTINCT email_address) AS `email`, m.`text`,
                                        a.address1, a.address2, a.city, 'PA' AS state,
                                        a.zip, m.office, m.displayFullName,
                                        GROUP_CONCAT(DISTINCT COALESCE(NULLIF(li.instrument, ''), i.instrument)) AS `instrument`,
                                        m.emergency_contact_name, m.emergency_contact_phone{$extraCols}
                                    FROM kcb_members m
                                    LEFT OUTER JOIN kcb_email_address e ON e.member_uid = m.UID
                                    LEFT OUTER JOIN kcb_address a ON a.member_uid = m.uid
                                    LEFT OUTER JOIN kcb_instrument i ON m.uid = i.member_uid
                                    LEFT OUTER JOIN lkp_instrument li ON i.instrument = li.instrument
                                    WHERE m.UID = :uid
                                    GROUP BY m.UID, lastName, firstName, m.`text`,
                                        address1, address2, city, state, zip, office, displayFullName,
                                        m.emergency_contact_name, m.emergency_contact_phone{$extraGroupBy}");
    }

    // Gets all active members
    public function getActiveMembers()
    {
        $pendingFilter = $this->ensurePendingOnboardingSchema() ? "\n                                        AND m.pending_info = 0" : "";
        return $this->getDb()->query("SELECT m.uid, m.firstName, CONCAT(IF(m.lastName IS NOT NULL AND m.lastName != '', CONCAT(m.lastName, IF(m.firstName IS NOT NULL AND m.firstName != '', ', ', '')), ''), IFNULL(m.firstName, '')) AS fullName,
                                        GROUP_CONCAT(DISTINCT email_address) AS `email`, m.`text`,
                                        a.address1, a.address2, a.city, a.state, a.zip, m.office,
                                        GROUP_CONCAT(DISTINCT li.display_text) AS `instrument`,
                                        m.emergency_contact_name, m.emergency_contact_phone
                                      FROM kcb_members m
                                      LEFT OUTER JOIN kcb_email_address e ON e.member_uid = m.UID
                                      LEFT OUTER JOIN kcb_address a ON a.member_uid = m.uid
                                      LEFT OUTER JOIN kcb_instrument i ON m.uid = i.member_uid
                                      LEFT OUTER JOIN lkp_instrument li ON i.instrument = li.instrument
                                      WHERE m.disabled = 0
                                        AND m.accountType <> 3{$pendingFilter}
                                      GROUP BY m.UID, fullName, m.`text`,
                                        address1, address2, city, state, zip, office,
                                        m.emergency_contact_name, m.emergency_contact_phone
                                      ORDER BY lastName, firstName");
    }

    // Gets all inactive members
    public function getInactiveMembers()
    {
        return $this->getDb()->query("SELECT m.uid, CONCAT(IF(m.lastName IS NOT NULL AND m.lastName != '', CONCAT(m.lastName, IF(m.firstName IS NOT NULL AND m.firstName != '', ', ', '')), ''), IFNULL(m.firstName, '')) AS fullName,
                                        GROUP_CONCAT(DISTINCT email_address) AS `email`, m.`text`,
                                        a.address1, a.address2, a.city, 'PA' as state, a.zip,
                                        m.disabled_dt_tm, GROUP_CONCAT(DISTINCT li.display_text) AS `instrument`
                                      FROM kcb_members m
                                      LEFT OUTER JOIN kcb_email_address e ON e.member_uid = m.UID
                                      LEFT OUTER JOIN kcb_address a ON a.member_uid = m.uid
                                      LEFT OUTER JOIN kcb_instrument i ON m.uid = i.member_uid
                                      LEFT OUTER JOIN lkp_instrument li ON i.instrument = li.instrument
                                      WHERE m.disabled = 1
                                      GROUP BY m.UID, fullName, m.`text`,
                                        address1, address2, city, state, zip, disabled_dt_tm
                                      ORDER BY lastName, firstName");
    }

    // Gets all pending members (awaiting approval OR activated and awaiting profile info)
    public function getPendingMembers()
    {
        if ($this->ensurePendingOnboardingSchema()) {
            return $this->getDb()->query("SELECT m.uid, m.firstName, m.lastName,
                                            CONCAT(IF(m.lastName IS NOT NULL AND m.lastName != '', CONCAT(m.lastName, IF(m.firstName IS NOT NULL AND m.firstName != '', ', ', '')), ''), IFNULL(m.firstName, '')) AS fullName,
                                            GROUP_CONCAT(DISTINCT email_address) AS `email`, m.`text`, m.estbd_dt_tm,
                                            GROUP_CONCAT(DISTINCT COALESCE(NULLIF(li.display_text, ''), i.instrument)) AS `instrument`,
                                            m.accountType, m.pending_info, m.activation_token,
                                            m.activated_dt_tm, m.reminder_count, m.last_reminder_dt_tm
                                          FROM kcb_members m
                                          LEFT OUTER JOIN kcb_email_address e ON e.member_uid = m.UID
                                          LEFT OUTER JOIN kcb_instrument i ON m.uid = i.member_uid
                                          LEFT OUTER JOIN lkp_instrument li ON i.instrument = li.instrument
                                          WHERE (m.accountType = 3 OR m.pending_info = 1)
                                            AND m.disabled = 0
                                          GROUP BY m.UID, m.firstName, m.lastName, fullName, m.`text`, m.estbd_dt_tm,
                                            m.accountType, m.pending_info, m.activation_token,
                                            m.activated_dt_tm, m.reminder_count, m.last_reminder_dt_tm
                                          ORDER BY m.estbd_dt_tm DESC, m.lastName, m.firstName");
        }

        return $this->getDb()->query("SELECT m.uid, m.firstName, m.lastName,
                                        CONCAT(IF(m.lastName IS NOT NULL AND m.lastName != '', CONCAT(m.lastName, IF(m.firstName IS NOT NULL AND m.firstName != '', ', ', '')), ''), IFNULL(m.firstName, '')) AS fullName,
                                        GROUP_CONCAT(DISTINCT email_address) AS `email`, m.`text`, m.estbd_dt_tm,
                                        GROUP_CONCAT(DISTINCT COALESCE(NULLIF(li.display_text, ''), i.instrument)) AS `instrument`,
                                        m.accountType, 0 AS pending_info, NULL AS activation_token,
                                        NULL AS activated_dt_tm, 0 AS reminder_count, NULL AS last_reminder_dt_tm
                                      FROM kcb_members m
                                      LEFT OUTER JOIN kcb_email_address e ON e.member_uid = m.UID
                                      LEFT OUTER JOIN kcb_instrument i ON m.uid = i.member_uid
                                      LEFT OUTER JOIN lkp_instrument li ON i.instrument = li.instrument
                                      WHERE m.accountType = 3 AND m.disabled = 0
                                      GROUP BY m.UID, m.firstName, m.lastName, fullName, m.`text`, m.estbd_dt_tm, m.accountType
                                      ORDER BY m.estbd_dt_tm DESC, m.lastName, m.firstName");
    }

    // Checks that the account shouldn't be locked out because more than 3 auth_code attempts were made in the last hour.
    public function accountLockedStatus($email)
    {
        $this->getDb()->bind("email", $email);
        return $this->getDb()->single("SELECT l.lst_tran_dt_tm
                                      FROM kcb_login_cd l
                                      INNER JOIN kcb_members m ON l.KCB_Members_UID=m.uid
                                      INNER JOIN kcb_email_address e ON e.member_uid=m.uid
                                      WHERE l.invalid_count >= 3
                                        AND DATE_ADD(l.lst_tran_dt_tm, INTERVAL 1 HOUR) > now()
                                        AND e.email_address = :email");
    }

    // Gets only the Auth_cd from the Login Cd table
    public function getAuthCd($email)
    {
        $this->getDb()->bind("email", $email);
        return $this->getDb()->row("SELECT lc.auth_cd, lc.lst_tran_dt_tm
                                    FROM kcb_login_cd lc
                                    INNER JOIN kcb_email_address e ON e.member_uid=lc.KCB_Members_UID
                                    WHERE e.email_address = :email");
    }

    // Get Invalid Count
    public function getInvalidCount($email)
    {
        $this->getDb()->bind("email", $email);
        return $this->getDb()->single("SELECT lc.invalid_count
                                       FROM kcb_login_cd lc
                                       INNER JOIN kcb_email_address e ON e.member_uid=lc.KCB_Members_UID
                                       WHERE e.email_address = :email");
    }

    // Gets whether or not user account has an address record
    public function getMemberAddressCount($uid)
    {
        $this->getDb()->bind("uid", $uid);
        return (int)$this->getDb()->single("SELECT COUNT(*)
                                            FROM kcb_address
                                            WHERE member_uid = :uid");
    }

    // Get Auth Cd GUID (with 365-day expiration check)
    public function getAuthCdGuid($email, $cookieAuthCd)
    {
        $this->getDb()->bind("email", $email);
        $this->getDb()->bind("cookieAuthCd", $cookieAuthCd);
        $retVal = $this->getDb()->single("SELECT a.auth_cd_guid
                                          FROM kcb_member_auth a
                                          INNER JOIN kcb_members m ON a.member_uid=m.uid
                                          INNER JOIN kcb_email_address e ON e.member_uid=m.uid
                                          WHERE e.email_address = :email
                                            AND a.auth_cd_guid = :cookieAuthCd
                                            AND a.lst_tran_dt_tm >= DATE_SUB(NOW(), INTERVAL 365 DAY)");

        return $retVal;
    }

    // Delete Auth Cd GUID (revocation on logoff or token invalidation)
    public function deleteAuthCdGuid($email, $cookieAuthCd = null)
    {
        $this->getDb()->bind("email", $email);
        if (!empty($cookieAuthCd)) {
            $this->getDb()->bind("cookieAuthCd", $cookieAuthCd);
            return $this->getDb()->query("DELETE a FROM kcb_member_auth a
                                          INNER JOIN kcb_members m ON a.member_uid=m.uid
                                          INNER JOIN kcb_email_address e ON e.member_uid=m.uid
                                          WHERE e.email_address = :email
                                            AND a.auth_cd_guid = :cookieAuthCd");
        } else {
            return $this->getDb()->query("DELETE a FROM kcb_member_auth a
                                          INNER JOIN kcb_members m ON a.member_uid=m.uid
                                          INNER JOIN kcb_email_address e ON e.member_uid=m.uid
                                          WHERE e.email_address = :email");
        }
    }

    // Get Auth Cd timestamp as epoch seconds using DB timezone
    public function getAuthCdTimestamp($email)
    {
        $this->getDb()->bind("email", $email);
        return $this->getDb()->single("SELECT UNIX_TIMESTAMP(lc.lst_tran_dt_tm)
                                          FROM kcb_login_cd lc
                                          INNER JOIN kcb_email_address e ON e.member_uid=lc.KCB_Members_UID
                                          WHERE e.email_address = :email");
    }

    // Get all the email addresses for the user
    public function getEmailAddresses($uid)
    {
        $this->getDb()->bind("uid", $uid);
        return $this->getDb()->query("SELECT email_address
                                      FROM kcb_email_address
                                      WHERE member_uid = :uid");
    }

    /**
     * Returns active email addresses for a member UID.
     *
     * @param int $uid
     * @return array
     */
    public function getActiveEmailAddresses($uid)
    {
        $this->getDb()->bind("uid", (int)$uid);
        return $this->getDb()->query("SELECT email_address
                                      FROM kcb_email_address
                                      WHERE member_uid = :uid
                                        AND (actv_flg = 1 OR actv_flg IS NULL)");
    }

    /**
     * Returns a flat list of non-empty active email strings for a member UID.
     *
     * @param int $uid
     * @return array
     */
    public function getActiveEmailList($uid)
    {
        $rows = $this->getActiveEmailAddresses($uid);
        $emails = [];
        foreach ((array)$rows as $row) {
            $addr = trim((string)($row['email_address'] ?? ''));
            if ($addr !== '') {
                $emails[] = $addr;
            }
        }
        return $emails;
    }

    // Get all instruments for the user
    public function getMemberInstruments($uid)
    {
        $this->getDb()->bind("uid", $uid);
        return $this->getDb()->query("SELECT instrument
                                      FROM kcb_instrument
                                      WHERE member_uid = :uid");
    }

    // Get Login Stats
    public function getLoginStats()
    {
        return $this->getDb()->query("SELECT logonValue, valid, estbd_dt_tm
                                      FROM kcb_logon_audit
                                      ORDER by UID desc");
    }

    // Get Login Stats for a specific date (YYYY-MM-DD)
    public function getDailyLoginStats($date)
    {
        $this->getDb()->bind("dt", $date . '%');
        return $this->getDb()->query("SELECT logonValue, valid, estbd_dt_tm
                                      FROM kcb_logon_audit
                                      WHERE estbd_dt_tm LIKE :dt
                                      ORDER by estbd_dt_tm desc");
    }

    /* UPDATE FUNCTIONS */
    public function setAuthCd($email, $guid)
    {
        $this->getDb()->bind("auth_cd_guid", $guid);
        $this->getDb()->bind("email", $email);
        $this->getDb()->bind("email2", $email);
        $this->getDb()->bind("email3", $email);
        $retVal = $this->getDb()->query("INSERT INTO kcb_member_auth (member_uid, auth_cd_guid, estbd_by, estbd_dt_tm, lst_updtd_by, lst_tran_dt_tm)
                                            SELECT m.uid, :auth_cd_guid, :email, now(), :email2, now()
                                            FROM kcb_members m
                                            INNER JOIN kcb_email_address e ON e.member_uid=m.uid
                                            WHERE e.email_address = :email3");

        return $retVal;
    }

    // Updates the login_cd invalid count
    public function setLoginCdInvalidCount($email, $ipAddress, $invalidCount)
    {
        $this->getDb()->bind("email", $email);
        $this->getDb()->bind("invalid_count", $invalidCount);
        $this->getDb()->bind("ip_address", $ipAddress);

        $retVal = $this->getDb()->query("UPDATE kcb_login_cd l 
                                            INNER JOIN kcb_email_address e ON e.member_uid=l.KCB_Members_UID
                                         SET l.invalid_count = :invalid_count, l.ip_address = :ip_address, l.lst_tran_dt_tm = now() WHERE e.email_address = :email");

        return $retVal;
    }

    // Upserts login_cd
    public function setLoginCd($uid, $randomNumber, $invalidCount, $ipAddress)
    {
        $this->getDb()->bind("KCB_Members_UID", $uid);
        $this->getDb()->bind("auth_cd", $randomNumber);
        $this->getDb()->bind("invalid_count", $invalidCount);
        $this->getDb()->bind("ip_address", $ipAddress);
        // Update variables...due to the way PDO handles variable names
        $this->getDb()->bind("invalid_count_upd", $invalidCount);
        $this->getDb()->bind("ip_address_upd", $ipAddress);
        $this->getDb()->bind("auth_cd_upd", $randomNumber);

        $retVal = $this->getDb()->query("INSERT INTO kcb_login_cd (KCB_Members_UID, auth_cd, invalid_count, ip_address, estbd_dt_tm, lst_tran_dt_tm)
                                         VALUES(:KCB_Members_UID, :auth_cd, :invalid_count, :ip_address, now(), now())
                                            ON DUPLICATE KEY UPDATE auth_cd=:auth_cd_upd, ip_address=:ip_address_upd, invalid_count=:invalid_count_upd, lst_tran_dt_tm=now()");

        return $retVal;
    }

    // Update user last login and login count
    public function updateLastLogin($email)
    {
        $this->getDb()->bind("email", $email);
        $retVal = $this->getDb()->query("UPDATE kcb_members m
                                         INNER JOIN kcb_email_address e ON e.member_uid=m.uid
                                         SET logonCount = logonCount + 1, lastLogon = now()
                                         WHERE e.email_address = :email");

        return $retVal;
    }

    // Logs login information
    public function logLogin($email, $success)
    {
        $this->getDb()->bind("email", $email);
        $this->getDb()->bind("success", $success);
        $retVal = $this->getDb()->query("INSERT INTO kcb_logon_audit (valid, logonValue, estbd_dt_tm)
                                         VALUES(:success, :email, now())");

        return $retVal;
    }

    public function insertMember($mbrArray, $updateUser)
    {
        $uid = 0;
        $text = null;
        $emergency_contact_name = null;
        $emergency_contact_phone = null;

        if (isset($mbrArray['text']) && $mbrArray['text'] !== '') {
            $text = $mbrArray['text'];
        }

        if (isset($mbrArray['emergency_contact_name']) && $mbrArray['emergency_contact_name'] !== '') {
            $emergency_contact_name = $mbrArray['emergency_contact_name'];
        }

        if (isset($mbrArray['emergency_contact_phone']) && $mbrArray['emergency_contact_phone'] !== '') {
            $emergency_contact_phone = $mbrArray['emergency_contact_phone'];
        }

        $this->getDb()->bind('firstName', $mbrArray['firstName']);
        $this->getDb()->bind('lastName', $mbrArray['lastName']);
        $this->getDb()->bind('text', $text);
        $this->getDb()->bind('emergency_contact_name', $emergency_contact_name);
        $this->getDb()->bind('emergency_contact_phone', $emergency_contact_phone);
        $this->getDb()->bind("updateUser", $updateUser);
        $this->getDb()->bind("updateUser2", $updateUser);

        if (!empty($mbrArray['displayFullName'])) {
            $this->getDb()->bind('displayFullName', "1");
        } else {
            $this->getDb()->bind('displayFullName', "0");
        }

        $retVal = $this->getDb()->query("INSERT INTO kcb_members(firstName, lastName, displayFullName, `text`,
                                            emergency_contact_name, emergency_contact_phone,
                                            estbd_dt_tm, estbd_by, lst_tran_dt_tm, lst_updtd_by)
                                         VALUES (:firstName, :lastName, :displayFullName, :text,
                                            :emergency_contact_name, :emergency_contact_phone,
                                            now(), :updateUser, now(), :updateUser2)");

        if ($retVal) {
            $uid = $this->getDb()->lastInsertId();
        }

        return $uid;
    }

    public function updatePendingMember($uid, $mbrArray, $updateUser)
    {
        $member = $this->getMemberRecord($uid);
        if (!$member) {
            return false;
        }

        $this->getDb()->bind('uid', $uid);
        $this->getDb()->bind("updateUser", $updateUser);

        $onboardingSql = $this->ensurePendingOnboardingSchema()
            ? ", pending_info = 0, activation_token = NULL, activated_dt_tm = COALESCE(activated_dt_tm, now()), info_completed_dt_tm = COALESCE(info_completed_dt_tm, now())"
            : "";

        $retVal = $this->getDb()->query("UPDATE kcb_members
                                         SET accountType = 0{$onboardingSql}, lst_tran_dt_tm=now(), lst_updtd_by = :updateUser
                                         WHERE UID = :uid");

        $pendingMemberActivated = ($retVal !== false);

        if ($pendingMemberActivated) {
            $retVal = $this->updateMember($uid, $mbrArray, $updateUser);
        }

        // Update email address, activate email and update who approved the user
        if ($pendingMemberActivated && $retVal !== false) {
            $retVal = $this->activateEmail($uid, $updateUser);
        }

        // Update instruments with who approved the user
        if ($pendingMemberActivated && $retVal !== false) {
            $retVal = $this->updateLastUpdateOnInstrument($uid, $updateUser);
        }

        return $pendingMemberActivated && $retVal !== false;
    }

    /**
     * Activates a pending member into the onboarding-awaiting-info state and assigns an activation token.
     *
     * @param int $uid
     * @param string $token
     * @param string $updateUser
     * @return bool
     */
    public function activatePendingMemberForOnboarding($uid, $token, $updateUser)
    {
        if (!$this->ensurePendingOnboardingSchema()) {
            return false;
        }

        $this->getDb()->bind('uid', (int)$uid);
        $this->getDb()->bind('token', $token);
        $this->getDb()->bind('updateUser', $updateUser);

        $retVal = $this->getDb()->query("UPDATE kcb_members
                                         SET accountType = 0,
                                             pending_info = 1,
                                             activation_token = :token,
                                             activated_dt_tm = COALESCE(activated_dt_tm, now()),
                                             info_completed_dt_tm = NULL,
                                             lst_tran_dt_tm = now(),
                                             lst_updtd_by = :updateUser
                                         WHERE UID = :uid
                                           AND disabled = 0
                                           AND (accountType = 3 OR pending_info = 1)");

        if ($retVal === false) {
            return false;
        }

        $emailRes = $this->activateEmail($uid, $updateUser);
        $instrRes = $this->updateLastUpdateOnInstrument($uid, $updateUser);

        return $emailRes !== false && $instrRes !== false;
    }

    /**
     * Retrieves an activated pending member waiting to complete info by activation token.
     *
     * @param string $token
     * @return array|false
     */
    public function getPendingMemberByToken($token)
    {
        if (!$this->ensurePendingOnboardingSchema()) {
            return false;
        }

        $this->getDb()->bind('token', $token);
        return $this->getDb()->row("SELECT m.uid, m.lastName, m.firstName,
                                        GROUP_CONCAT(DISTINCT email_address) AS `email`, m.`text`,
                                        a.address1, a.address2, a.city, 'PA' AS state,
                                        a.zip, m.office, m.displayFullName,
                                        GROUP_CONCAT(DISTINCT COALESCE(NULLIF(li.instrument, ''), i.instrument)) AS `instrument`,
                                        m.emergency_contact_name, m.emergency_contact_phone,
                                        m.accountType, m.pending_info, m.activation_token,
                                        m.activated_dt_tm, m.info_completed_dt_tm,
                                        m.reminder_count, m.last_reminder_dt_tm, m.disabled
                                    FROM kcb_members m
                                    LEFT OUTER JOIN kcb_email_address e ON e.member_uid = m.UID
                                    LEFT OUTER JOIN kcb_address a ON a.member_uid = m.uid
                                    LEFT OUTER JOIN kcb_instrument i ON m.uid = i.member_uid
                                    LEFT OUTER JOIN lkp_instrument li ON i.instrument = li.instrument
                                    WHERE m.activation_token = :token
                                      AND m.disabled = 0
                                      AND m.pending_info = 1
                                    GROUP BY m.UID, m.lastName, m.firstName, m.`text`,
                                        a.address1, a.address2, a.city, state, a.zip, m.office, m.displayFullName,
                                        m.emergency_contact_name, m.emergency_contact_phone,
                                        m.accountType, m.pending_info, m.activation_token,
                                        m.activated_dt_tm, m.info_completed_dt_tm,
                                        m.reminder_count, m.last_reminder_dt_tm, m.disabled");
    }

    /**
     * Retrieves a member record if they are currently awaiting profile completion.
     *
     * @param int $uid
     * @return array|null
     */
    public function getPendingMemberForOnboarding($uid)
    {
        if (!$this->ensurePendingOnboardingSchema()) {
            return null;
        }

        $record = $this->getMemberRecord((int)$uid);
        if (!$record || (int)($record['disabled'] ?? 1) !== 0 || (int)($record['pending_info'] ?? 0) !== 1) {
            return null;
        }

        return $record;
    }

    /**
     * Marks onboarding profile completion finished and invalidates the single-use activation token.
     *
     * @param int $uid
     * @param string $updateUser
     * @return bool
     */
    public function markPendingInfoCompleted($uid, $updateUser)
    {
        if (!$this->ensurePendingOnboardingSchema()) {
            return false;
        }

        $this->getDb()->bind('uid', (int)$uid);
        $this->getDb()->bind('updateUser', $updateUser);
        $retVal = $this->getDb()->query("UPDATE kcb_members
                                         SET accountType = 0,
                                             pending_info = 0,
                                             activation_token = NULL,
                                             info_completed_dt_tm = now(),
                                             lst_tran_dt_tm = now(),
                                             lst_updtd_by = :updateUser
                                         WHERE UID = :uid
                                           AND disabled = 0");
        return $retVal !== false;
    }

    /**
     * Marks a pending/onboarding member as declined, disables their account, and clears tokens/flags.
     *
     * @param int $uid
     * @param string $updateUser
     * @return bool
     */
    public function declinePendingMembership($uid, $updateUser)
    {
        $hasSchema = $this->ensurePendingOnboardingSchema();
        $onboardingSql = $hasSchema
            ? ", pending_info = 0, activation_token = NULL, info_completed_dt_tm = NULL"
            : "";

        $this->getDb()->bind('uid', (int)$uid);
        $this->getDb()->bind('updateUser', $updateUser);
        $retVal = $this->getDb()->query("UPDATE kcb_members
                                         SET disabled = 1,
                                             disabled_dt_tm = now(){$onboardingSql},
                                             lst_tran_dt_tm = now(),
                                             lst_updtd_by = :updateUser
                                         WHERE UID = :uid
                                           AND disabled = 0");
        return $retVal !== false;
    }

    /**
     * Deactivates all email rows for a member UID so they receive no further emails.
     *
     * @param int $uid
     * @param string $updateUser
     * @return bool
     */
    public function deactivateMemberEmails($uid, $updateUser)
    {
        $this->getDb()->bind('uid', (int)$uid);
        $this->getDb()->bind('updateUser', $updateUser);
        $retVal = $this->getDb()->query("UPDATE kcb_email_address
                                         SET actv_flg = 0,
                                             lst_tran_dt_tm = now(),
                                             lst_updtd_by = :updateUser
                                         WHERE member_uid = :uid");
        return $retVal !== false;
    }

    /**
     * Ensures an onboarding member has an activation token if one was missing.
     *
     * @param int $uid
     * @param string $token
     * @param string $updateUser
     * @return bool
     */
    public function setActivationTokenIfMissing($uid, $token, $updateUser)
    {
        if (!$this->ensurePendingOnboardingSchema()) {
            return false;
        }

        $this->getDb()->bind('uid', (int)$uid);
        $this->getDb()->bind('token', $token);
        $this->getDb()->bind('updateUser', $updateUser);
        $retVal = $this->getDb()->query("UPDATE kcb_members
                                         SET activation_token = :token,
                                             activated_dt_tm = COALESCE(activated_dt_tm, now()),
                                             lst_tran_dt_tm = now(),
                                             lst_updtd_by = :updateUser
                                         WHERE UID = :uid
                                           AND (activation_token IS NULL OR activation_token = '')");
        return $retVal !== false;
    }

    /**
     * Increments reminder count and updates last reminder timestamp.
     *
     * @param int $uid
     * @param string $updateUser
     * @return bool
     */
    public function recordReminderSent($uid, $updateUser)
    {
        if (!$this->ensurePendingOnboardingSchema()) {
            return false;
        }

        $this->getDb()->bind('uid', (int)$uid);
        $this->getDb()->bind('updateUser', $updateUser);
        $retVal = $this->getDb()->query("UPDATE kcb_members
                                         SET reminder_count = reminder_count + 1,
                                             last_reminder_dt_tm = now(),
                                             lst_tran_dt_tm = now(),
                                             lst_updtd_by = :updateUser
                                         WHERE UID = :uid");
        return $retVal !== false;
    }

    /**
     * Fetches activated members who have not completed their info and are due for an automated reminder.
     *
     * @param string $firstCutoffDt  Y-m-d H:i:s cutoff for first reminder
     * @param string $repeatCutoffDt Y-m-d H:i:s cutoff for subsequent reminders
     * @param int $maxReminders
     * @return array
     */
    public function getPendingMembersDueForReminder($firstCutoffDt, $repeatCutoffDt, $maxReminders = 3)
    {
        if (!$this->ensurePendingOnboardingSchema()) {
            return [];
        }

        $this->getDb()->bind('firstCutoff', $firstCutoffDt);
        $this->getDb()->bind('repeatCutoff', $repeatCutoffDt);
        $this->getDb()->bind('maxReminders', (int)$maxReminders);

        return $this->getDb()->query("SELECT m.uid, m.firstName, m.lastName,
                                        GROUP_CONCAT(DISTINCT e.email_address) AS `email`,
                                        m.activation_token, m.activated_dt_tm,
                                        m.reminder_count, m.last_reminder_dt_tm
                                      FROM kcb_members m
                                      LEFT OUTER JOIN kcb_email_address e ON e.member_uid = m.UID
                                      WHERE m.disabled = 0
                                        AND m.accountType = 0
                                        AND m.pending_info = 1
                                        AND m.info_completed_dt_tm IS NULL
                                        AND m.reminder_count < :maxReminders
                                        AND (
                                            (m.reminder_count = 0 AND m.activated_dt_tm IS NOT NULL AND m.activated_dt_tm <= :firstCutoff)
                                            OR
                                            (m.reminder_count >= 1 AND m.last_reminder_dt_tm IS NOT NULL AND m.last_reminder_dt_tm <= :repeatCutoff)
                                        )
                                      GROUP BY m.UID, m.firstName, m.lastName,
                                        m.activation_token, m.activated_dt_tm,
                                        m.reminder_count, m.last_reminder_dt_tm
                                      ORDER BY m.activated_dt_tm ASC");
    }

    /**
     * Checks whether an email address is already owned by a different member UID.
     *
     * @param string $email
     * @param int $uid
     * @return bool
     */
    public function emailBelongsToOtherMember($email, $uid)
    {
        $this->getDb()->bind('email', trim($email));
        $this->getDb()->bind('uid', (int)$uid);
        return (int)$this->getDb()->single("SELECT COUNT(*)
                                           FROM kcb_email_address
                                           WHERE LOWER(email_address) = LOWER(:email)
                                             AND member_uid <> :uid") > 0;
    }

    /**
     * Checks whether an email address is actively owned by another active member UID.
     *
     * @param string $email
     * @param int $excludeUid
     * @return bool
     */
    public function emailUsedByOtherActiveMember($email, $excludeUid)
    {
        $pendingFilter = $this->ensurePendingOnboardingSchema() ? " AND m.pending_info = 0" : "";
        $this->getDb()->bind('email', trim((string)$email));
        $this->getDb()->bind('uid', (int)$excludeUid);
        return (int)$this->getDb()->single("SELECT COUNT(*)
                                           FROM kcb_email_address e
                                           INNER JOIN kcb_members m ON m.UID = e.member_uid
                                           WHERE LOWER(e.email_address) = LOWER(:email)
                                             AND e.member_uid <> :uid
                                             AND (e.actv_flg = 1 OR e.actv_flg IS NULL)
                                             AND m.disabled = 0
                                             AND m.accountType <> 3{$pendingFilter}") > 0;
    }

    /**
     * Returns active member email rows for Exchange Online contact synchronization.
     *
     * @param int|null $uid Optional single member UID filter
     * @return array
     */
    public function getAllActiveMemberContactRows($uid = null)
    {
        $pendingFilter = $this->ensurePendingOnboardingSchema() ? " AND m.pending_info = 0" : "";
        $uidFilter = '';
        if ($uid !== null && (int)$uid > 0) {
            $this->getDb()->bind('uid', (int)$uid);
            $uidFilter = " AND m.UID = :uid";
        }

        return $this->getDb()->query("SELECT m.UID AS uid, m.firstName, m.lastName, e.email_address
                                      FROM kcb_members m
                                      INNER JOIN kcb_email_address e ON e.member_uid = m.UID
                                      WHERE m.disabled = 0
                                        AND m.accountType <> 3{$pendingFilter}
                                        AND (e.actv_flg = 1 OR e.actv_flg IS NULL)
                                        AND e.email_address IS NOT NULL
                                        AND TRIM(e.email_address) <> ''{$uidFilter}
                                      ORDER BY m.lastName, m.firstName, m.UID");
    }

    /**
     * Inserts or updates a member's address row cleanly.
     *
     * @param int $uid
     * @param array $mbrArray
     * @param string $updateUser
     * @return mixed
     */
    public function upsertAddress($uid, $mbrArray, $updateUser)
    {
        if ($this->getMemberAddressCount($uid) > 0) {
            return $this->updateAddress($uid, $mbrArray, $updateUser);
        }

        return $this->insertAddress($uid, $mbrArray, $updateUser);
    }

    /**
     * Returns lookup map of instrument code => display label.
     *
     * @return array
     */
    public function getInstrumentDisplayMap()
    {
        $rows = $this->getDb()->query("SELECT instrument, display_text FROM lkp_instrument");
        $map = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (!empty($row['instrument'])) {
                    $map[$row['instrument']] = $row['display_text'] ?: $row['instrument'];
                }
            }
        }
        return $map;
    }

    public function reactivateMember($uid, $mbrArray, $updateUser)
    {
        $this->getDb()->bind('uid', $uid);
        $this->getDb()->bind("updateUser", $updateUser);

        $retVal = $this->getDb()->query("UPDATE kcb_members
                                         SET accountType = 0, lst_tran_dt_tm=now(), lst_updtd_by = :updateUser
                                         WHERE UID = :uid");

        $inactiveMemberActivated = $retVal > 0;

        if ($inactiveMemberActivated) {
            $this->getDb()->bind('uid', $uid);
            $this->getDb()->bind("updateUser", $updateUser);
            $this->getDb()->query("UPDATE kcb_members
                                     SET disabled = 0, disabled_dt_tm = NULL, lst_tran_dt_tm = now(), lst_updtd_by = :updateUser
                                     WHERE UID = :uid");
            $retVal = $this->updateMember($uid, $mbrArray, $updateUser);
        }

        // Update email address, activate email and update who approved the user
        if ($inactiveMemberActivated && $retVal !== false) {
            $emailCount = $this->getEmailAddresses($uid);

            if (count($emailCount) > 0) {
                // Activate any emails the user might have
                $this->activateEmail($uid, $updateUser);
            }
        }

        // Update instruments with who approved the user
        if ($inactiveMemberActivated && $retVal !== false) {
            $retVal = $this->updateLastUpdateOnInstrument($uid, $updateUser);
        }

        return $inactiveMemberActivated && $retVal !== false;
    }

    public function updateMember($uid, $mbrArray, $updateUser)
    {
        $text = null;
        $emergency_contact_name = null;
        $emergency_contact_phone = null;

        if (isset($mbrArray['text']) && $mbrArray['text'] !== '') {
            $text = $mbrArray['text'];
        }

        if (isset($mbrArray['emergency_contact_name']) && $mbrArray['emergency_contact_name'] !== '') {
            $emergency_contact_name = $mbrArray['emergency_contact_name'];
        }

        if (isset($mbrArray['emergency_contact_phone']) && $mbrArray['emergency_contact_phone'] !== '') {
            $emergency_contact_phone = $mbrArray['emergency_contact_phone'];
        }

        $this->getDb()->bind('uid', $uid);
        $this->getDb()->bind('firstName', $mbrArray['firstName']);
        $this->getDb()->bind('lastName', $mbrArray['lastName']);
        $this->getDb()->bind('text', $text);
        $this->getDb()->bind('emergency_contact_name', $emergency_contact_name);
        $this->getDb()->bind('emergency_contact_phone', $emergency_contact_phone);
        $this->getDb()->bind('updateUser', $updateUser);

        if (!empty($mbrArray['displayFullName'])) {
            $this->getDb()->bind('displayFullName', "1");
        } else {
            $this->getDb()->bind('displayFullName', "0");
        }

        $retVal = $this->getDb()->query("UPDATE kcb_members 
                                         SET firstName = :firstName, lastName = :lastName, 
                                             displayFullName = :displayFullName, `text` = :text,
                                             emergency_contact_name = :emergency_contact_name,
                                             emergency_contact_phone = :emergency_contact_phone,
                                             lst_tran_dt_tm=now(), lst_updtd_by = :updateUser
                                         WHERE UID = :uid");

        return $retVal;
    }

    public function removeMember($uid, $updateUser)
    {
        $this->getDb()->bind('uid', $uid);
        $this->getDb()->bind("updateUser", $updateUser);

        $retVal = $this->getDb()->query("UPDATE kcb_members SET disabled = 1, disabled_dt_tm = now(), lst_tran_dt_tm = now(), lst_updtd_by = :updateUser WHERE UID = :uid");

        return $retVal;
    }

    public function deleteMember($uid, $updateUser)
    {
        $this->getDb()->bind('uid', $uid);

        $retVal = $this->getDb()->query("DELETE FROM kcb_members WHERE UID = :uid");

        return $retVal;
    }

    public function insertAddress($uid, $mbrArray, $updateUser)
    {
        $this->getDb()->bind('uid', $uid);
        $this->getDb()->bind('address1', $mbrArray['address1']);
        $this->getDb()->bind('address2', $mbrArray['address2'] ?? '');
        $this->getDb()->bind('city', $mbrArray['city']);
        $this->getDb()->bind('zip', $mbrArray['zip']);
        $this->getDb()->bind("updateUser", $updateUser);
        $this->getDb()->bind("updateUser1", $updateUser);

        $retVal = $this->getDb()->query("INSERT INTO kcb_address (member_uid, address1, address2, city, state, zip, estbd_by, estbd_dt_tm, lst_tran_dt_tm, lst_updtd_by) VALUES(:uid, :address1, :address2,:city, 'PA', :zip, :updateUser, now(), now(), :updateUser1)");

        return $retVal;
    }

    public function updateAddress($uid, $mbrArray, $updateUser)
    {
        $this->getDb()->bind('uid', $uid);
        $this->getDb()->bind('address1', $mbrArray['address1']);
        $this->getDb()->bind('address2', $mbrArray['address2'] ?? '');
        $this->getDb()->bind('city', $mbrArray['city']);
        $this->getDb()->bind('zip', $mbrArray['zip']);
        $this->getDb()->bind("updateUser", $updateUser);

        $retVal = $this->getDb()->query("UPDATE kcb_address SET address1 = :address1, address2 = :address2, city = :city, zip = :zip, lst_tran_dt_tm = now(), lst_updtd_by = :updateUser WHERE member_uid = :uid");

        return $retVal;
    }

    public function addEmail($email, $uid, $updateUser)
    {
        $this->getDb()->bind("email", $email);
        $this->getDb()->bind("uid", $uid);
        $this->getDb()->bind("updateUser1", $updateUser);
        $this->getDb()->bind("updateUser2", $updateUser);
        $retVal = $this->getDb()->query("INSERT INTO kcb_email_address(member_uid, email_address, estbd_dt_tm, estbd_by, lst_tran_dt_tm, lst_updtd_by) VALUES(:uid, :email, now(), :updateUser1, now(), :updateUser2)");

        return $retVal;
    }

    // Delete emails for active users, that way if they add it back we don't have to re-activate the email
    public function delEmail($email, $uid)
    {
        $this->getDb()->bind("email", $email);
        $this->getDb()->bind("uid", $uid);
        $retVal = $this->getDb()->query("DELETE FROM kcb_email_address WHERE member_uid=:uid AND email_address=:email");

        return $retVal;
    }

    public function delAllEmails($uid)
    {
        $this->getDb()->bind("uid", $uid);
        $retVal = $this->getDb()->query("DELETE FROM kcb_email_address WHERE member_uid=:uid");

        return $retVal;
    }

    // If the user is being "deleted", deactivate the emails from the system, but leave them in case they come back we
    // have a copy of their email addresses and don't need to re-enter them
    public function deactivateEmail($email, $uid, $updateUser)
    {
        $this->getDb()->bind("email", $email);
        $this->getDb()->bind("uid", $uid);
        $this->getDb()->bind("updateUser", $updateUser);
        $retVal = $this->getDb()->query("UPDATE kcb_email_address SET actv_flg = 0, lst_tran_dt_tm = now(), lst_updtd_by = :updateUser WHERE member_uid=:uid AND email_address=:email");

        return $retVal;
    }

    public function addInstrument($instrument, $uid, $updateUser)
    {
        $this->getDb()->bind("instrument", $instrument);
        $this->getDb()->bind("uid", $uid);
        $this->getDb()->bind("updateUser1", $updateUser);
        $this->getDb()->bind("updateUser2", $updateUser);
        $retVal = $this->getDb()->query("INSERT INTO kcb_instrument(member_uid, instrument, estbd_dt_tm, estbd_by, lst_tran_dt_tm, lst_updtd_by) VALUES(:uid, :instrument, now(), :updateUser1, now(), :updateUser2)");

        return $retVal;
    }

    public function delInstrument($instrument, $uid)
    {
        $this->getDb()->bind("instrument", $instrument);
        $this->getDb()->bind("uid", $uid);
        $retVal = $this->getDb()->query("DELETE FROM kcb_instrument WHERE member_uid=:uid AND instrument=:instrument");

        return $retVal;
    }

    public function activateEmail($uid, $updateUser)
    {
        $this->getDb()->bind('uid', $uid);
        $this->getDb()->bind("updateUser", $updateUser);
        return $this->getDb()->query("UPDATE kcb_email_address SET actv_flg = 1, lst_tran_dt_tm=now(), lst_updtd_by = :updateUser WHERE member_uid = :uid");
    }

    public function updateLastUpdateOnInstrument($uid, $updateUser)
    {
        $this->getDb()->bind('uid', $uid);
        $this->getDb()->bind("updateUser", $updateUser);
        return $this->getDb()->query("UPDATE kcb_instrument SET lst_tran_dt_tm=now(), lst_updtd_by = :updateUser WHERE member_uid = :uid");
    }


    /* Homepage Messages */
    public function addHomepageMessage($title, $message, $message_type, $start_dt, $end_dt, $updateUser)
    {
        $this->getDb()->bind("title", $title);
        $this->getDb()->bind("message", $message);
        $this->getDb()->bind("message_type", $message_type);
        $this->getDb()->bind("start_dt", date("Y-m-d H:i:s", strtotime($start_dt)));
        $this->getDb()->bind("end_dt", date("Y-m-d H:i:s", strtotime($end_dt)));
        $this->getDb()->bind("updateUser1", $updateUser);
        $this->getDb()->bind("updateUser2", $updateUser);

        return $this->getDb()->query("INSERT INTO kcb_homepage_messages(title, message, message_type, start_dt, end_dt, estbd_dt_tm, estbd_by, lst_tran_dt_tm, lst_updtd_by) VALUES(:title, :message, :message_type, :start_dt, :end_dt, now(), :updateUser1, now(), :updateUser2)");
    }

    public function editHomepageMessage($uid, $title, $message, $message_type, $start_dt, $end_dt, $updateUser)
    {
        $this->getDb()->bind("uid", $uid);
        $this->getDb()->bind("title", $title);
        $this->getDb()->bind("message", $message);
        $this->getDb()->bind("message_type", $message_type);
        $this->getDb()->bind("start_dt", date("Y-m-d H:i:s", strtotime($start_dt)));
        $this->getDb()->bind("end_dt", date("Y-m-d H:i:s", strtotime($end_dt)));
        $this->getDb()->bind("updateUser", $updateUser);

        return $this->getDb()->query("UPDATE kcb_homepage_messages SET title=:title, message=:message, message_type=:message_type, start_dt=:start_dt, end_dt=:end_dt, lst_tran_dt_tm=now(), lst_updtd_by=:updateUser WHERE uid=:uid");
    }

    public function getHomepageMessageRecord($uid)
    {
        $this->getDb()->bind("uid", $uid);
        return $this->getDb()->row("SELECT title, message, message_type, DATE(start_dt) as start_dt, DATE(end_dt) as end_dt FROM kcb_homepage_messages WHERE uid=:uid");
    }

    public function getHomepageMessages()
    {
        return $this->getDb()->query("SELECT uid, title, message, message_type, DATE(start_dt) as start_dt, DATE(end_dt) as end_dt FROM kcb_homepage_messages");
    }

    /* Check whether the provided date falls inside any existing homepage message range. */
    public function homepageMessageDateConflictCheck($date)
    {
        $timestamp = strtotime($date);
        if ($timestamp === false) {
            return 0;
        }

        $this->getDb()->bind("date", date("Y-m-d H:i:s", $timestamp));
        return (int)$this->getDb()->single("SELECT COUNT(uid) FROM kcb_homepage_messages WHERE :date BETWEEN start_dt AND end_dt");
    }

    /* Schedule methods */
    public function getSchedules()
    {
        return $this->getDb()->query("SELECT UID, Title, DATE_FORMAT(concertBegin, '%Y-%m-%dT%H:%i') as concertBegin, pants, chair, address FROM kcb_schedule ORDER BY concertBegin");
    }

    public function getScheduleRecord($uid)
    {
        $this->getDb()->bind("uid", $uid);
        return $this->getDb()->row("SELECT Title AS title, DATE_FORMAT(concertBegin, '%Y-%m-%dT%H:%i') as concertBegin, pants, chair, address FROM kcb_schedule WHERE UID = :uid");
    }

    public function addSchedule($title, $concertBegin, $pants, $chair, $address, $updateUser)
    {
        $this->getDb()->bind("title", $title);
        $this->getDb()->bind("concertBegin", date("Y-m-d H:i:s", strtotime($concertBegin)));
        $this->getDb()->bind("pants", $pants);
        $this->getDb()->bind("chair", $chair);
        $this->getDb()->bind("address", $address);
        $this->getDb()->bind("updateUser1", $updateUser);
        $this->getDb()->bind("updateUser2", $updateUser);

        return $this->getDb()->query("INSERT INTO kcb_schedule(Title, concertBegin, pants, chair, address, estbd_dt_tm, estbd_by, lst_tran_dt_tm, lst_updtd_by) VALUES(:title, :concertBegin, :pants, :chair, :address, now(), :updateUser1, now(), :updateUser2)");
    }

    public function editSchedule($uid, $title, $concertBegin, $pants, $chair, $address, $updateUser)
    {
        $this->getDb()->bind("uid", $uid);
        $this->getDb()->bind("title", $title);
        $this->getDb()->bind("concertBegin", date("Y-m-d H:i:s", strtotime($concertBegin)));
        $this->getDb()->bind("pants", $pants);
        $this->getDb()->bind("chair", $chair);
        $this->getDb()->bind("address", $address);
        $this->getDb()->bind("updateUser", $updateUser);

        return $this->getDb()->query("UPDATE kcb_schedule SET Title = :title, concertBegin = :concertBegin, pants = :pants, chair = :chair, address = :address, lst_tran_dt_tm = now(), lst_updtd_by = :updateUser WHERE UID = :uid");
    }

    /* PRIVATE FUNCTIONS */
    private function getDb()
    {
        return $this->db;
    }

    private function setDb($db)
    {
        $this->db = $db;
    }
}
