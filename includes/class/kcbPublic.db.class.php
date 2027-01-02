<?php
require_once "db.class.php";

class KCBPublicDb
{
    private const CURRENT_CONCERT_CACHE_KEY = 'kcb_public_current_concert';
    private const CONCERT_SCHEDULE_CACHE_KEY = 'kcb_public_concert_schedule';
    private const HOMEPAGE_MESSAGES_CACHE_KEY = 'kcb_public_homepage_messages';

    private $db;

    public function __construct(?DB $db = null)
    {
        $this->setDB($db ?? new DB());
    }

    /* Private functions */
    private function getDb()
    {
        return $this->db;
    }

    private function setDb($db)
    {
        $this->db = $db;
    }

    private function getFirstName($name)
    {
        $name_parts = explode(' ', $name);
        return $name_parts[0];
    }

    private function getLastName($name)
    {
        $name_parts = explode(' ', $name);
        return $name_parts[count($name_parts) - 1];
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

    /* Select Queries */
    public function getCurrentConcert()
    {
        $cacheKey = self::CURRENT_CONCERT_CACHE_KEY;
        $cached = $this->getCached($cacheKey, $cacheHit);
        if ($cacheHit) {
            return $cached;
        }

        $concert = $this->getDb()->row("SELECT concertBegin, Title, pants, chair, address
                                        FROM kcb_schedule
                                        WHERE concertBegin >= CURRENT_TIMESTAMP
                                        ORDER BY concertBegin");
        $this->setCached($cacheKey, $concert, 60);
        return $concert;
    }

    public function getConcertSchedule()
    {
        $cacheKey = self::CONCERT_SCHEDULE_CACHE_KEY;
        $cached = $this->getCached($cacheKey, $cacheHit);
        if ($cacheHit) {
            return $cached;
        }

        $schedule = $this->getDb()->query("SELECT concertBegin, Title, pants, chair, address
                                          FROM kcb_schedule
                                          WHERE year(concertBegin) = year(CURRENT_TIMESTAMP)
                                          ORDER BY concertBegin");
        $this->setCached($cacheKey, $schedule, 3600);
        return $schedule;
    }

    public function getHomepageMessages()
    {
        $cacheKey = self::HOMEPAGE_MESSAGES_CACHE_KEY;
        $cached = $this->getCached($cacheKey, $cacheHit);
        if ($cacheHit) {
            return $cached;
        }

        $messages = $this->getDb()->query("SELECT title, message, message_type
                                          FROM kcb_homepage_messages
                                          WHERE start_dt <= CURRENT_TIMESTAMP
                                            AND end_dt >= CURRENT_TIMESTAMP
                                          ORDER BY start_dt");
        $this->setCached($cacheKey, $messages, 300);
        return $messages;
    }

    public static function clearScheduleCache()
    {
        self::clearCached(self::CURRENT_CONCERT_CACHE_KEY);
        self::clearCached(self::CONCERT_SCHEDULE_CACHE_KEY);
    }

    public static function clearHomepageMessagesCache()
    {
        self::clearCached(self::HOMEPAGE_MESSAGES_CACHE_KEY);
    }

    private function getCached($key, &$cacheHit)
    {
        $cacheHit = false;
        if (!function_exists('apcu_fetch') || !apcu_enabled()) {
            return null;
        }

        return apcu_fetch($key, $cacheHit);
    }

    private function setCached($key, $value, $ttl)
    {
        if (function_exists('apcu_store') && apcu_enabled()) {
            apcu_store($key, $value, $ttl);
        }
    }

    private static function clearCached($key)
    {
        if (function_exists('apcu_delete') && apcu_enabled()) {
            apcu_delete($key);
        }
    }

    public function checkDupPendingUser($email)
    {
        $this->getDb()->bind("email", trim((string)$email));
        $result = $this->getDb()->query("SELECT email_address
                                      FROM kcb_email_address
                                      WHERE LOWER(email_address) = LOWER(:email)");
        return !empty($result);
    }

    public function checkRecentUser()
    {
        return $this->getDb()->query("SELECT ip_address
                                      FROM kcb_members
                                      WHERE estbd_dt_tm >= NOW() - INTERVAL 5 MINUTE");
    }

    private function sanitizeInterval($interval, $default = '1 HOUR')
    {
        $allowed = [
            '1 MINUTE',
            '5 MINUTE',
            '15 MINUTE',
            '30 MINUTE',
            '1 HOUR',
            '2 HOUR',
            '4 HOUR',
            '12 HOUR',
            '1 DAY',
            '7 DAY',
            '30 DAY',
        ];
        $interval = strtoupper(trim($interval));
        return in_array($interval, $allowed, true) ? $interval : $default;
    }

    public function countRecentSubmissionsByIp($ipAddress, $interval = '1 HOUR')
    {
        $this->getDb()->bind("ipAddress", $ipAddress);
        $interval = $this->sanitizeInterval($interval, '1 HOUR');
        return (int)$this->getDb()->single("SELECT COUNT(*)
                                           FROM kcb_members
                                           WHERE ip_address = :ipAddress
                                             AND estbd_dt_tm >= NOW() - INTERVAL " . $interval);
    }

    public function countRecentSubmissionsByEmail($email, $interval = '1 DAY')
    {
        $this->getDb()->bind("email", $email);
        $interval = $this->sanitizeInterval($interval, '1 DAY');
        return (int)$this->getDb()->single("SELECT COUNT(*)
                                           FROM kcb_email_address
                                           WHERE email_address = :email
                                             AND estbd_dt_tm >= NOW() - INTERVAL " . $interval);
    }

    /* Update Queries */
    public function addPendingUser($joinArray, $updateUser, $ipAddress)
    {
        $this->getDb()->bind("firstName", $this->getFirstName($joinArray["txtName"]));
        $this->getDb()->bind("lastName", $this->getLastName($joinArray["txtName"]));
        $this->getDb()->bind("phone", $joinArray["txtPhone"]);
        $this->getDb()->bind("updateUser1", $updateUser);
        $this->getDb()->bind("updateUser2", $updateUser);
        $this->getDb()->bind("ipAddress", $ipAddress);
        $retVal = $this->getDb()->query("INSERT INTO kcb_members(accountType, firstName, lastName, `text`,
                                            estbd_by, estbd_dt_tm, lst_updtd_by, lst_tran_dt_tm, disabled, ip_address)
                                         VALUES(3, :firstName, :lastName, :phone,
                                            :updateUser1, now(), :updateUser2, now(), 0, :ipAddress)");

        // Return key value
        if ($retVal) {
            return $this->getDb()->lastInsertId();
        } else {
            return -1;
        }
    }

    public function addInstrument($instrument, $uid, $updateUser)
    {
        $this->getDb()->bind("instrument", $instrument);
        $this->getDb()->bind("uid", $uid);
        $this->getDb()->bind("updateUser1", $updateUser);
        $this->getDb()->bind("updateUser2", $updateUser);
        return $this->getDb()->query("INSERT INTO kcb_instrument(member_uid, instrument, estbd_dt_tm,
                                            estbd_by, lst_tran_dt_tm, lst_updtd_by)
                                         VALUES(:uid, :instrument, now(), :updateUser1, now(), :updateUser2)");
    }

    public function addEmail($email, $uid, $updateUser)
    {
        $this->getDb()->bind("email", $email);
        $this->getDb()->bind("uid", $uid);
        $this->getDb()->bind("updateUser1", $updateUser);
        $this->getDb()->bind("updateUser2", $updateUser);
        return $this->getDb()->query("INSERT INTO kcb_email_address(member_uid, email_address, actv_flg,
                                            estbd_dt_tm, estbd_by, lst_tran_dt_tm, lst_updtd_by)
                                         VALUES(:uid, :email, 0, now(), :updateUser1, now(), :updateUser2)");
    }
}
