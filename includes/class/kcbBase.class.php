<?php
/*
    This class is the base KCB class. All top level functions should be included here
*/

require_once "kcbLogger.class.php";
require_once "log.class.php";
require_once __DIR__ . '/../../vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

class KcbBase
{
    /** @var KcbLogger */
    private $logger;

    /** @var Log */
    private $log;

    /** @var bool Flag tracking whether global error handlers are registered */
    private static $handlersRegistered = false;

    public function __construct($startSession = true)
    {
        $this->logger = KcbLogger::getInstance();
        $this->log = new Log();

        // Show errors if dev environment
        $this->defaultSettings($this->isDevEnv());

        if ($startSession && session_status() == PHP_SESSION_NONE) {
            $secure = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on')
                || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
            session_set_cookie_params([
                'lifetime' => 0,
                'path'     => '/',
                'domain'   => '',
                'secure'   => $secure,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            session_start();
        }
    }

    /**
     * Backward-compatible log message method with optional level & context
     *
     * @param string|\Throwable $message
     * @param string $level
     * @param array $context
     */
    public function logMessage($message, $level = 'error', array $context = [])
    {
        $this->logger->log($level, $message, $context);
    }

    public function logDebug($message, array $context = [])    { $this->logger->debug($message, $context); }
    public function logInfo($message, array $context = [])     { $this->logger->info($message, $context); }
    public function logNotice($message, array $context = [])   { $this->logger->notice($message, $context); }
    public function logWarning($message, array $context = [])  { $this->logger->warning($message, $context); }
    public function logError($message, array $context = [])    { $this->logger->error($message, $context); }
    public function logCritical($message, array $context = []) { $this->logger->critical($message, $context); }

    public function sendEmail($toAddress, $message, $title, $html = true, $ccAddress = null, $replyToAddress = null, $replyToName = '')
    {
        $toList = $this->parseEmailAddresses($toAddress);
        $ccList = $this->parseEmailAddresses($ccAddress);
        $replyToList = $this->parseEmailAddresses($replyToAddress);
        $safeReplyToName = trim((string)preg_replace('/[\r\n]+/', ' ', (string)$replyToName));

        if (empty($toList)) {
            $this->logger->error("Cannot send email: no valid recipient address provided", [
                'to'       => $toAddress,
                'cc'       => $ccAddress,
                'reply_to' => $replyToAddress,
                'subject'  => $title,
            ]);
            return false;
        }

        $serverName = isset($_SERVER['SERVER_NAME']) ? $_SERVER['SERVER_NAME'] : '';
        $isLocalLoopback = in_array($serverName, ['localhost', '127.0.0.1', '::1'], true);
        $isTestEnv = strtolower((string)getenv('APP_ENV')) === 'testing' || (defined('KCB_TESTING') && KCB_TESTING === true);

        // Simulate outbound email on localhost or test environments unless Brevo credentials are provided
        if (($isLocalLoopback || $isTestEnv) && empty(getenv('APPSETTING_BREVO_USERNAME'))) {
            $logContext = ['to' => $toList, 'subject' => $title];
            if (!empty($ccList)) {
                $logContext['cc'] = $ccList;
            }
            if (!empty($replyToList)) {
                $logContext['reply_to'] = $replyToList;
            }
            $this->logger->info("Email sending simulated on localhost", $logContext);
            return true;
        }

        $mail = new PHPMailer(true);

        try {
            //Server settings
            $mail->SMTPDebug = SMTP::DEBUG_OFF;                      //Enable verbose debug output with DEBUG_SERVER
            $mail->isSMTP();                                            //Send using SMTP
            $mail->Host       = 'smtp-relay.brevo.com';                 //Set the SMTP server to send through
            $mail->SMTPAuth   = true;                                   //Enable SMTP authentication
            $mail->Username   = getenv('APPSETTING_BREVO_USERNAME');    //SMTP username
            $mail->Password   = getenv('APPSETTING_BREVO_PASSWORD');    //SMTP password
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;            //Enable implicit TLS encryption
            $mail->Port       = 587;                                    //TCP port to connect to; use 587 if you have set `SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS`

            //Recipients
            $mail->setFrom('jonathang@keystoneconcertband.com', 'KCB Website');
            foreach ($toList as $recipient) {
                $mail->addAddress($recipient);
            }
            foreach ($ccList as $ccRecipient) {
                $mail->addCC($ccRecipient);
            }
            foreach ($replyToList as $replyRecipient) {
                $mail->addReplyTo($replyRecipient, count($replyToList) === 1 ? $safeReplyToName : '');
            }

            //Content
            $mail->isHTML($html);
            $mail->Subject = $title;
            $mail->Body    = $message;

            $mail->send();
            $logContext = ['to' => $toList, 'subject' => $title];
            if (!empty($ccList)) {
                $logContext['cc'] = $ccList;
            }
            if (!empty($replyToList)) {
                $logContext['reply_to'] = $replyToList;
            }
            $this->logger->info("Email dispatched successfully", $logContext);
            return true;
        } catch (Exception $e) {
            $this->logger->error("Message could not be sent. Mailer Error: {$mail->ErrorInfo}", [
                'to'       => $toList,
                'cc'       => $ccList,
                'reply_to' => $replyToList,
                'subject'  => $title,
                'error'    => $mail->ErrorInfo,
            ]);
            return false;
        }
    }

    /**
     * Returns the configured webmaster email address.
     *
     * @return string
     */
    public static function getWebmasterEmail()
    {
        return getenv('APPSETTING_WEBMASTER_EMAIL')
            ?: (getenv('WEBMASTER_EMAIL') ?: 'webmaster@keystoneconcertband.com');
    }

    /**
     * Returns true only when executing on the main production site
     * (www.keystoneconcertband.com / keystoneconcertband.com / webserver-prod),
     * excluding dev.keystoneconcertband.com, localhost, and local CLI environments.
     *
     * @return bool
     */
    public static function isMainProductionSite()
    {
        $rawHost = $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? '');
        $host = strtolower(trim((string)$rawHost));
        if ($host !== '') {
            $host = preg_replace('/:\d+$/', '', $host);
            return in_array($host, ['www.keystoneconcertband.com', 'keystoneconcertband.com'], true);
        }

        // CLI / background execution fallback
        $azureSiteName = strtolower(trim((string)(getenv('WEBSITE_SITE_NAME') ?: getenv('APPSETTING_WEBSITE_SITE_NAME'))));
        if ($azureSiteName === 'webserver-prod') {
            return true;
        }
        if ($azureSiteName === 'webserver-dev') {
            return false;
        }

        $configuredUrl = getenv('APPSETTING_SITE_URL') ?: getenv('SITE_URL');
        if (!empty($configuredUrl)) {
            $parsedHost = strtolower((string)parse_url(trim((string)$configuredUrl), PHP_URL_HOST));
            return in_array($parsedHost, ['www.keystoneconcertband.com', 'keystoneconcertband.com'], true);
        }

        return false;
    }

    /**
     * Returns the configured band director email address on the main production site only.
     * Returns an empty string on dev/staging/localhost testing environments.
     *
     * @return string
     */
    public static function getBandDirectorEmail()
    {
        if (!self::isMainProductionSite()) {
            return '';
        }

        return getenv('APPSETTING_BAND_DIRECTOR_EMAIL')
            ?: (getenv('BAND_DIRECTOR_EMAIL') ?: 'kcbmaestro@hotmail.com');
    }

    /**
     * Renders the shared Keystone Concert Band website & rehearsal overview HTML block
     * used in welcome/onboarding emails.
     *
     * @param string|null $baseUrl
     * @return string
     */
    public static function buildBandSiteOverviewHtml($baseUrl = null)
    {
        $base = !empty($baseUrl) ? rtrim((string)$baseUrl, '/') : self::getSiteBaseUrl();
        $homeUrl = htmlspecialchars($base . '/index.php', ENT_QUOTES, 'UTF-8');
        $loginUrl = htmlspecialchars($base . '/members/reauth.php', ENT_QUOTES, 'UTF-8');
        $overviewUrl = htmlspecialchars($base . '/members/index.php', ENT_QUOTES, 'UTF-8');
        $myInfoUrl = htmlspecialchars($base . '/members/myInfo.php', ENT_QUOTES, 'UTF-8');
        $rosterUrl = htmlspecialchars($base . '/members/currentMembers.php', ENT_QUOTES, 'UTF-8');
        $musicUrl = htmlspecialchars($base . '/members/music.php', ENT_QUOTES, 'UTF-8');
        $docsUrl = htmlspecialchars($base . '/members/documents.php', ENT_QUOTES, 'UTF-8');
        $bylawsUrl = htmlspecialchars($base . '/assets/docs/KCB_Bylaws_2021.pdf', ENT_QUOTES, 'UTF-8');
        $policiesUrl = htmlspecialchars($base . '/assets/docs/KCB_Policy_March_2023.pdf', ENT_QUOTES, 'UTF-8');
        $concertsUrl = htmlspecialchars($base . '/concerts.php', ENT_QUOTES, 'UTF-8');

        return "<div style='margin:24px 0;padding:16px 20px;background-color:#f8f9fa;border:1px solid #dee2e6;border-left:4px solid #008cba;border-radius:4px;font-family:Arial,sans-serif;font-size:14px;line-height:1.5;'>"
            . "<h3 style='margin:0 0 10px 0;font-size:16px;color:#008cba;'>About the Keystone Concert Band Website</h3>"
            . "<p style='margin:0 0 10px 0;'>Explore everything available in our Member Area on <a href='{$homeUrl}'>keystoneconcertband.com</a>:</p>"
            . "<p style='margin:0 0 10px 0;'><strong>How Member Login Works:</strong> There is no password to remember—click <strong>Member Login</strong> in the top menu (or visit <a href='{$loginUrl}'>Member Login</a>) and enter your email address on file to receive a one-time login code.</p>"
            . "<ul style='margin:0 0 12px 18px;padding:0;'>"
            . "<li style='margin-bottom:6px;'><a href='{$myInfoUrl}'><strong>My Info</strong></a>: View or update your phone number, mailing address, email addresses, emergency contact, instruments, and public roster display preference anytime.</li>"
            . "<li style='margin-bottom:6px;'><a href='{$rosterUrl}'><strong>Current Members</strong></a>: Member directory showing fellow musicians in the band.</li>"
            . "<li style='margin-bottom:6px;'><a href='{$musicUrl}'><strong>Music Library</strong></a>: Browse pieces in the band library along with notes and reference links.</li>"
            . "<li style='margin-bottom:6px;'><a href='{$docsUrl}'><strong>Band Documents</strong></a>: Access band files, including the <a href='{$bylawsUrl}'>KCB Bylaws</a> and <a href='{$policiesUrl}'>Band Policies</a>.</li>"
            . "</ul>"
            . "<p style='margin:0;color:#555;'><strong>Rehearsals:</strong> Wednesdays from 7:00 PM to 9:00 PM (early February through mid-December) in the community room at Good Shepherd Lutheran Church, 3700 Rutherford St., Harrisburg (Paxtang).</p>"
            . "</div>";
    }

    /**
     * Resolves the canonical base URL for links inside emails.
     *
     * @return string
     */
    public static function getSiteBaseUrl()
    {
        $configured = getenv('APPSETTING_SITE_URL') ?: getenv('SITE_URL');
        if (!empty($configured)) {
            return rtrim(trim((string)$configured), '/');
        }

        $host = $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? '');
        $host = trim((string)$host);
        if ($host !== '' && preg_match('/^[a-zA-Z0-9.-]+(:\d+)?$/', $host)) {
            $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
                || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);
            $scheme = $isHttps ? 'https' : 'http';
            return $scheme . '://' . $host;
        }

        return 'https://www.keystoneconcertband.com';
    }

    /**
     * Normalizes a single email string, comma-separated list, or array into unique valid addresses.
     *
     * @param string|array|null $addresses
     * @return array
     */
    private function parseEmailAddresses($addresses)
    {
        if (empty($addresses)) {
            return [];
        }

        $rawItems = is_array($addresses) ? $addresses : preg_split('/[,;]+/', (string)$addresses);
        $valid = [];
        foreach ($rawItems as $item) {
            $email = trim((string)$item);
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                $valid[strtolower($email)] = $email;
            }
        }

        return array_values($valid);
    }

    private function defaultSettings($showErrors)
    {
        if ($showErrors) {
            ini_set('display_errors', 1);
            ini_set('display_startup_errors', 1);
            error_reporting(-1);
        } else {
            ini_set('display_errors', 0);
            ini_set('display_startup_errors', 0);
            error_reporting(E_ALL & ~E_DEPRECATED);
        }

        // Set timezone so that times are displayed correctly
        date_default_timezone_set('America/New_York');

        $this->registerGlobalHandlers();
    }

    /**
     * Register global exception, error, and shutdown handlers
     */
    private function registerGlobalHandlers()
    {
        if (defined('KCB_TESTING') && KCB_TESTING === true) {
            return;
        }
        if (self::$handlersRegistered) {
            return;
        }
        self::$handlersRegistered = true;

        $logger = $this->logger;

        // Global uncaught exception handler
        set_exception_handler(function (\Throwable $throwable) use ($logger) {
            $logger->critical("Uncaught Exception: " . $throwable->getMessage(), [
                'exception' => $throwable,
            ]);

            if (!headers_sent()) {
                http_response_code(500);
            }

            // Return JSON if an API call or request accepts JSON
            $isApi = (isset($_SERVER['REQUEST_URI']) && strpos($_SERVER['REQUEST_URI'], '/api/') !== false)
                || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false);

            if ($isApi) {
                header('Content-Type: application/json');
                echo json_encode(['error' => 'An internal server error occurred. The incident has been logged.']);
            } else {
                echo "<h1>Internal Server Error</h1><p>An unexpected error occurred. The incident has been logged.</p>";
            }
        });

        // Global PHP error/warning handler
        set_error_handler(function ($severity, $message, $file, $line) use ($logger) {
            if (!(error_reporting() & $severity)) {
                return false;
            }

            $context = ['file' => $file, 'line' => $line];

            switch ($severity) {
                case E_USER_ERROR:
                case E_RECOVERABLE_ERROR:
                    $logger->error("PHP Error: $message", $context);
                    break;
                case E_WARNING:
                case E_USER_WARNING:
                    $logger->warning("PHP Warning: $message", $context);
                    break;
                case E_NOTICE:
                case E_USER_NOTICE:
                    $logger->notice("PHP Notice: $message", $context);
                    break;
                default:
                    $logger->debug("PHP Note ($severity): $message", $context);
                    break;
            }

            return false; // Allow standard PHP handler flow
        });

        // Fatal shutdown handler
        register_shutdown_function(function () use ($logger) {
            $lastError = error_get_last();
            if ($lastError && in_array($lastError['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
                $logger->emergency("Fatal PHP Shutdown: " . $lastError['message'], [
                    'file' => $lastError['file'],
                    'line' => $lastError['line'],
                    'type' => $lastError['type'],
                ]);
            }
        });
    }

    private function isDevEnv()
    {
        $serverName = isset($_SERVER['SERVER_NAME']) ? $_SERVER['SERVER_NAME'] : '';
        return strpos($serverName, 'dev') !== false || strpos($serverName, 'localhost') !== false;
    }
}
