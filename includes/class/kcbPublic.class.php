<?php
require_once "kcbBase.class.php";
require_once "kcbPublic.db.class.php";

class KCBPublic
{
    private $db;
    private $kcb;

    public function __construct(?KcbBase $kcb = null, ?KCBPublicDb $db = null)
    {
        // Anonymous read-only pages should not create a session, allowing HTTP caching.
        $this->setKcb($kcb ?? new KcbBase(false));
        $this->setDB($db ?? new KCBPublicDb());
    }

    public function getCurrentConcert()
    {
        return $this->getDb()->getCurrentConcert();
    }

    public function getConcertSchedule()
    {
        return $this->getDb()->getConcertSchedule();
    }

    public function getHomepageMessages()
    {
        return $this->getDb()->getHomepageMessages();
    }

    public function joinSubmit($joinArray)
    {
        $webUser = "JOIN_REQUEST";

        // Verify user filled out all the correct fields
        $response = $this->validateJoin($joinArray);

        if (empty($response)) {
            // Check for spam
            $response = $this->processSpam($joinArray);

            if (empty($response)) {
                try {
                    $this->getDb()->beginTransaction();

                    // Add user
                    $ipAddress = $this->getUserIpAddr();
                    $uid = $this->getDb()->addPendingUser($joinArray, $webUser, $ipAddress);

                    // Add email
                    if ($uid > 0) {
                        if ($this->getDb()->addEmail($joinArray['txtEmail'], $uid, $webUser)) {
                            // Loop through each instrument and add
                            foreach ($joinArray['chkInstrument'] as $instr) {
                                if (!$this->getDb()->addInstrument($instr, $uid, $webUser)) {
                                    $this->getDb()->rollBackTransaction();
                                    $response = "instrument_add_error";
                                    $this->getKcb()->logError("Failed to add instrument for join request", ['uid' => $uid, 'instrument' => $instr]);
                                    break;
                                }
                            }
                        } else {
                            $this->getDb()->rollBackTransaction();
                            $response = "email_add_error";
                            $this->getKcb()->logError("Failed to add email for join request", ['uid' => $uid, 'email' => $joinArray['txtEmail'] ?? '']);
                        }
                    } else {
                        $this->getDb()->rollBackTransaction();
                        $response = "add_error";
                        $this->getKcb()->logError("Failed to insert pending member record for join request");
                    }

                    // Everything above was successful, save the transaction and send email notification
                    if (empty($response)) {
                        $this->getDb()->executeTransaction();
                        $this->getKcb()->logInfo("Band join application submitted successfully", [
                            'name'  => $joinArray['txtName'] ?? '',
                            'email' => $joinArray['txtEmail'] ?? '',
                            'uid'   => $uid,
                        ]);

                        $emailResponse = $this->processEmail($joinArray, $uid);
                        if ($emailResponse === "success") {
                            $response = "success";
                        } else {
                            $this->getKcb()->logError("Join request notification email failed: " . $emailResponse);
                            $response = "Unable to send notification email. Your request was saved.";
                        }
                    }
                } catch (Exception $e) {
                    $this->getKcb()->logError("Database exception during join submission", ['exception' => $e]);
                    $this->getDb()->rollBackTransaction();
                    $response = "db_error";
                }
            }
        }
        return $response;
    }

    public function validateFormSubmission($formArray, $csrfSessionKey)
    {
        if (empty($formArray['csrf_token']) || empty($_SESSION[$csrfSessionKey]) ||
            !hash_equals($_SESSION[$csrfSessionKey], $formArray['csrf_token'])) {
            $this->getKcb()->logWarning("Form submission rejected: CSRF token invalid or missing", [
                'session_key' => $csrfSessionKey,
            ]);
            return "Invalid form submission.";
        }

        $response = $this->validateSpamProtection($formArray);
        return $response === null ? "" : $response;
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

    private function getKcb()
    {
        return $this->kcb;
    }

    private function setKcb($kcb)
    {
        $this->kcb = $kcb;
    }

    private function validateJoin($joinArray)
    {
        $response = "";

        $name = isset($joinArray['txtName']) ? trim($joinArray['txtName']) : '';
        $phone = isset($joinArray['txtPhone']) ? trim($joinArray['txtPhone']) : '';
        $email = isset($joinArray['txtEmail']) ? trim($joinArray['txtEmail']) : '';
        $playLength = isset($joinArray['txtPlayLength']) ? trim($joinArray['txtPlayLength']) : '';
        $instruments = isset($joinArray['chkInstrument']) ? $joinArray['chkInstrument'] : [];

        if ($name === '') {
            $response = "Name is required.";
        } elseif (!empty($joinArray['honeypot'])) {
            $response = "Invalid request.";
        } elseif ($phone !== '' && strlen(preg_replace('/\D/', '', $phone)) < 10) {
            $response = "Phone number must be at least 10 digits.";
        } elseif ($email === '') {
            $response = "Email is required.";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $response = "Please enter a valid email address.";
        } elseif ($playLength === '') {
            $response = "Length of time playing is required.";
        } elseif (!is_array($instruments) || empty($instruments)) {
            $response = "Please choose at least one instrument that you play.";
        }

        return $response;
    }

    private function validateSpamProtection($formArray)
    {
        if (!empty($formArray['honeypot'])) {
            $this->getKcb()->logWarning("Spam honeypot field triggered on public form submission", [
                'ip' => $this->getUserIpAddr(),
            ]);
            return "Invalid request.";
        }

        if (empty($formArray['jsCheck']) || $formArray['jsCheck'] !== 'enabled') {
            $this->getKcb()->logWarning("Public form submission rejected: jsCheck disabled or missing", [
                'ip' => $this->getUserIpAddr(),
            ]);
            return "Please enable JavaScript to submit this form.";
        }

        if (empty($formArray['formCreatedAt']) || !ctype_digit($formArray['formCreatedAt'])) {
            $this->getKcb()->logWarning("Public form submission rejected: invalid timestamp token", [
                'ip' => $this->getUserIpAddr(),
            ]);
            return "Invalid form submission.";
        }

        $formAge = time() - (int)$formArray['formCreatedAt'];
        if ($formAge < 3) {
            $this->getKcb()->logNotice("Public form submission rejected: completed in < 3s (bot speedrun)", [
                'form_age' => $formAge,
                'ip'       => $this->getUserIpAddr(),
            ]);
            return "Please take a moment to complete the form before submitting.";
        }

        if ($formAge > 3600) {
            $this->getKcb()->logNotice("Public form submission rejected: token expired (> 1 hour)", [
                'form_age' => $formAge,
                'ip'       => $this->getUserIpAddr(),
            ]);
            return "The form session has expired. Please refresh the page and try again.";
        }

        if (!empty($_SERVER['HTTP_REFERER'])) {
            $refererHost = $this->normalizeHost(parse_url($_SERVER['HTTP_REFERER'], PHP_URL_HOST));
            $requestHost = $this->normalizeHost(isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : $_SERVER['SERVER_NAME']);

            if ($refererHost && $requestHost && !$this->hostsMatch($refererHost, $requestHost)) {
                $this->getKcb()->logWarning("Public form submission rejected: referer mismatch", [
                    'referer' => $refererHost,
                    'host'    => $requestHost,
                    'ip'      => $this->getUserIpAddr(),
                ]);
                return "Invalid form submission source.";
            }
        }

        return null;
    }

    private function normalizeHost($host)
    {
        $host = strtolower(trim((string)$host));
        if ($host === '') {
            return '';
        }

        $host = preg_replace('/:\d+$/', '', $host);
        return $host;
    }

    private function hostsMatch($refererHost, $requestHost)
    {
        if ($refererHost === $requestHost) {
            return true;
        }

        // Allow the same site to be served from or redirected through a subdomain
        // such as dev.example.com vs example.com, or www.example.com vs example.com.
        return (
            substr($refererHost, -strlen('.' . $requestHost)) === '.' . $requestHost ||
            substr($requestHost, -strlen('.' . $refererHost)) === '.' . $refererHost
        );
    }

    public function sendBookingRequestEmail($bookArray)
    {
        $rawName = trim((string)($bookArray['txtName'] ?? ''));
        $rawPhone = trim((string)($bookArray['txtPhone'] ?? ''));
        $rawEmail = trim((string)($bookArray['txtEmail'] ?? ''));
        $rawComments = trim((string)($bookArray['txtComments'] ?? ''));

        $displayName = $rawName !== '' ? $rawName : 'Not Provided';
        $validReplyEmail = ($rawEmail !== '' && filter_var($rawEmail, FILTER_VALIDATE_EMAIL) !== false)
            ? $rawEmail
            : null;

        $concertsUrl = KcbBase::getSiteBaseUrl() . '/concerts.php';
        $preheader = "New KCB concert booking request from {$displayName}.";
        $message = $this->buildInquiryEmailHtml([
            'title'          => 'KCB Booking Request',
            'eyebrow'        => 'Keystone Concert Band &bull; Booking Inquiry',
            'heading'        => $displayName,
            'intro'          => 'An organizer submitted a concert booking request via the Keystone Concert Band website.',
            'preheader'      => $preheader,
            'rows'           => [
                ['label' => 'Name', 'html' => htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8'), 'bold' => true],
                ['label' => 'Email', 'html' => $this->formatEmailForHtml($rawEmail, $validReplyEmail)],
                ['label' => 'Phone', 'html' => $this->formatPhoneForHtml($rawPhone)],
            ],
            'commentsLabel'  => 'Booking Information',
            'commentsHtml'   => $this->formatCommentsForHtml($rawComments),
            'replyEmail'     => $validReplyEmail,
            'replySubject'   => 'Re: Your Keystone Concert Band Booking Request',
            'replyLabel'     => 'Reply to Requester',
            'secondaryUrl'   => $concertsUrl,
            'secondaryLabel' => 'View Concert Schedule',
            'footerSource'   => 'Sent automatically from the Keystone Concert Band Booking Form.',
        ]);

        $subject = $rawName !== ''
            ? 'KCB Booking Request - ' . preg_replace('/[\r\n]+/', ' ', $rawName)
            : 'KCB Booking Request';

        if ($this->kcb->sendEmail(KcbBase::getWebmasterEmail(), $message, $subject, true, null, $validReplyEmail, $rawName)) {
            $this->kcb->logInfo("Public booking request submitted successfully", ['name' => $rawName, 'email' => $rawEmail]);
            return "success";
        }

        $this->kcb->logError("Public booking request email failed to send", ['name' => $rawName, 'email' => $rawEmail]);
        return "Unable to send email. Please try again later.";
    }

    private function processEmail($joinArray, $uid = null)
    {
        $rawName = trim((string)($joinArray['txtName'] ?? ''));
        $rawPhone = trim((string)($joinArray['txtPhone'] ?? ''));
        $rawEmail = trim((string)($joinArray['txtEmail'] ?? ''));
        $rawPlayLength = trim((string)($joinArray['txtPlayLength'] ?? ''));
        $rawComments = trim((string)($joinArray['txtComments'] ?? ''));

        $displayName = $rawName !== '' ? $rawName : 'Not Provided';
        $validReplyEmail = ($rawEmail !== '' && filter_var($rawEmail, FILTER_VALIDATE_EMAIL) !== false)
            ? $rawEmail
            : null;

        $instrumentLabels = $this->formatJoinInstruments($joinArray['chkInstrument'] ?? []);
        if (!empty($instrumentLabels)) {
            $badges = array_map(function ($label) {
                $safeLabel = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
                return "<span style='display:inline-block;background-color:#e0f2fe;color:#0369a1;border:1px solid #bae6fd;border-radius:999px;padding:3px 11px;font-size:13px;font-weight:600;margin:2px 6px 2px 0;'>{$safeLabel}</span>";
            }, $instrumentLabels);
            $instrumentsHtml = implode('', $badges);
            $instrumentsSummary = implode(', ', $instrumentLabels);
        } else {
            $instrumentsHtml = "<span style='color:#64748b;'>Not Provided</span>";
            $instrumentsSummary = 'Not Provided';
        }

        $playLengthText = $rawPlayLength !== '' ? $rawPlayLength : 'Not Provided';
        $safePlayLength = htmlspecialchars($playLengthText, ENT_QUOTES, 'UTF-8');

        $uidBadgeHtml = ($uid !== null && (int)$uid > 0)
            ? "<span style='display:inline-block;background-color:rgba(255,255,255,0.18);color:#ffffff;border:1px solid rgba(255,255,255,0.35);border-radius:999px;padding:2px 10px;font-size:12px;font-weight:600;margin-left:8px;'>Pending ID #" . (int)$uid . "</span>"
            : '';

        $pendingUrl = KcbBase::getSiteBaseUrl() . '/members/pendingMembers.php';
        $preheader = "New KCB join request from {$displayName} ({$instrumentsSummary}, {$playLengthText}).";

        $message = $this->buildInquiryEmailHtml([
            'title'          => 'KCB Join Request',
            'eyebrow'        => 'Keystone Concert Band &bull; New Pending Member',
            'heading'        => $displayName,
            'subtitleBadge'  => $uidBadgeHtml,
            'intro'          => 'A request to join the Keystone Concert Band has been added to the Pending Members queue.',
            'preheader'      => $preheader,
            'rows'           => [
                ['label' => 'Name', 'html' => htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8'), 'bold' => true],
                ['label' => 'Email', 'html' => $this->formatEmailForHtml($rawEmail, $validReplyEmail)],
                ['label' => 'Phone', 'html' => $this->formatPhoneForHtml($rawPhone)],
                ['label' => 'Instrument(s)', 'html' => $instrumentsHtml, 'compact' => true],
                ['label' => 'Length of Play', 'html' => $safePlayLength],
            ],
            'commentsLabel'  => 'Additional Comments / Questions',
            'commentsHtml'   => $this->formatCommentsForHtml($rawComments),
            'replyEmail'     => $validReplyEmail,
            'replySubject'   => 'Re: Your Keystone Concert Band Join Request',
            'replyLabel'     => 'Reply to Applicant',
            'secondaryUrl'   => $pendingUrl,
            'secondaryLabel' => 'Review Pending Members',
            'footerSource'   => 'Sent automatically from the Keystone Concert Band Join Form.',
        ]);

        $subject = $rawName !== ''
            ? 'KCB Join Request - ' . preg_replace('/[\r\n]+/', ' ', $rawName)
            : 'KCB Join Request';

        if ($this->kcb->sendEmail(KcbBase::getWebmasterEmail(), $message, $subject, true, null, $validReplyEmail, $rawName)) {
            $response = "success";
        } else {
            $response = "Unable to save request. Please try again later.";
        }

        return $response;
    }

    private function formatEmailForHtml($rawEmail, $validReplyEmail)
    {
        if ($validReplyEmail !== null) {
            $safeEmail = htmlspecialchars($validReplyEmail, ENT_QUOTES, 'UTF-8');
            return "<a href='mailto:{$safeEmail}' style='color:#008cba;text-decoration:none;font-weight:600;'>{$safeEmail}</a>";
        }
        $safeEmailRaw = htmlspecialchars($rawEmail !== '' ? $rawEmail : 'Not Provided', ENT_QUOTES, 'UTF-8');
        return "<span style='color:#64748b;'>{$safeEmailRaw}</span>";
    }

    private function formatPhoneForHtml($rawPhone)
    {
        if ($rawPhone === '') {
            return "<span style='color:#64748b;'>Not Provided</span>";
        }
        $phoneDigits = preg_replace('/\D/', '', $rawPhone);
        if (strlen($phoneDigits) === 11 && $phoneDigits[0] === '1') {
            $phoneDigits = substr($phoneDigits, 1);
        }
        $formattedPhone = strlen($phoneDigits) === 10
            ? '(' . substr($phoneDigits, 0, 3) . ') ' . substr($phoneDigits, 3, 3) . '-' . substr($phoneDigits, 6, 4)
            : $rawPhone;
        $safePhone = htmlspecialchars($formattedPhone, ENT_QUOTES, 'UTF-8');
        if ($phoneDigits !== '') {
            $safeTel = htmlspecialchars($phoneDigits, ENT_QUOTES, 'UTF-8');
            return "<a href='tel:{$safeTel}' style='color:#0f172a;text-decoration:none;'>{$safePhone}</a>";
        }
        return $safePhone;
    }

    private function formatCommentsForHtml($rawComments)
    {
        if ($rawComments !== '') {
            return "<div style='margin:0;color:#1e293b;font-size:14px;line-height:1.6;'>" . nl2br(htmlspecialchars($rawComments, ENT_QUOTES, 'UTF-8')) . "</div>";
        }
        return "<div style='margin:0;color:#64748b;font-style:italic;font-size:14px;'>None provided</div>";
    }

    private function buildInquiryEmailHtml(array $config)
    {
        $title = htmlspecialchars((string)($config['title'] ?? 'KCB Notification'), ENT_QUOTES, 'UTF-8');
        $eyebrow = (string)($config['eyebrow'] ?? 'Keystone Concert Band');
        $safeHeading = htmlspecialchars((string)($config['heading'] ?? ''), ENT_QUOTES, 'UTF-8');
        $subtitleBadge = (string)($config['subtitleBadge'] ?? '');
        $safeIntro = htmlspecialchars((string)($config['intro'] ?? ''), ENT_QUOTES, 'UTF-8');
        $safePreheader = htmlspecialchars((string)($config['preheader'] ?? ''), ENT_QUOTES, 'UTF-8');
        $submittedAt = htmlspecialchars(date('M j, Y \a\t g:i A T'), ENT_QUOTES, 'UTF-8');

        $rows = (array)($config['rows'] ?? []);
        $rowsHtml = '';
        $rowCount = count($rows);
        foreach ($rows as $idx => $row) {
            $isLast = ($idx === $rowCount - 1);
            $borderStyle = $isLast ? '' : 'border-bottom:1px solid #e2e8f0;';
            $cellPadding = !empty($row['compact']) ? '10px 14px' : '12px 14px';
            $valueWeight = !empty($row['bold']) ? 'font-weight:600;' : '';
            $safeLabel = htmlspecialchars((string)($row['label'] ?? ''), ENT_QUOTES, 'UTF-8');
            $valueHtml = (string)($row['html'] ?? '');

            $rowsHtml .= "
                                <tr>
                                    <td style='width:34%;padding:12px 14px;background-color:#f8fafc;{$borderStyle}font-size:13px;font-weight:600;color:#475569;vertical-align:top;'>{$safeLabel}</td>
                                    <td style='padding:{$cellPadding};{$borderStyle}font-size:14px;{$valueWeight}color:#0f172a;vertical-align:top;'>{$valueHtml}</td>
                                </tr>";
        }

        $safeCommentsLabel = htmlspecialchars((string)($config['commentsLabel'] ?? 'Comments'), ENT_QUOTES, 'UTF-8');
        $commentsHtml = (string)($config['commentsHtml'] ?? '');

        $replyEmail = $config['replyEmail'] ?? null;
        $replyButtonHtml = '';
        $replyHintHtml = '';
        if ($replyEmail !== null && $replyEmail !== '') {
            $replySubject = rawurlencode((string)($config['replySubject'] ?? 'Re: Keystone Concert Band'));
            $replyLabel = htmlspecialchars((string)($config['replyLabel'] ?? 'Reply'), ENT_QUOTES, 'UTF-8');
            $replyHref = htmlspecialchars('mailto:' . $replyEmail . '?subject=' . $replySubject, ENT_QUOTES, 'UTF-8');
            $replyButtonHtml = "<a href='{$replyHref}' style='display:inline-block;background-color:#008cba;color:#ffffff;text-decoration:none;font-size:14px;font-weight:600;padding:11px 20px;border-radius:6px;margin-right:10px;margin-bottom:8px;'>{$replyLabel}</a>";
            $safeReplyEmail = htmlspecialchars($replyEmail, ENT_QUOTES, 'UTF-8');
            $replyHintHtml = "Hit <strong>Reply</strong> in your email client to respond directly to {$safeReplyEmail}.<br>";
        }

        $secondaryUrl = htmlspecialchars((string)($config['secondaryUrl'] ?? ''), ENT_QUOTES, 'UTF-8');
        $secondaryLabel = htmlspecialchars((string)($config['secondaryLabel'] ?? ''), ENT_QUOTES, 'UTF-8');
        $secondaryButtonHtml = ($secondaryUrl !== '' && $secondaryLabel !== '')
            ? "<a href='{$secondaryUrl}' style='display:inline-block;background-color:#f1f5f9;color:#0f172a;border:1px solid #cbd5e1;text-decoration:none;font-size:14px;font-weight:600;padding:10px 18px;border-radius:6px;margin-bottom:8px;'>{$secondaryLabel}</a>"
            : '';

        $safeFooterSource = htmlspecialchars((string)($config['footerSource'] ?? 'Sent automatically from the Keystone Concert Band website.'), ENT_QUOTES, 'UTF-8');

        return "<!DOCTYPE html>
<html lang='en'>
<head>
    <meta charset='utf-8'>
    <meta name='viewport' content='width=device-width, initial-scale=1.0'>
    <title>{$title}</title>
</head>
<body style='margin:0;padding:0;background-color:#f1f5f9;font-family:-apple-system,BlinkMacSystemFont,\"Segoe UI\",Roboto,Helvetica,Arial,sans-serif;color:#0f172a;-webkit-font-smoothing:antialiased;'>
    <div style='display:none;max-height:0;overflow:hidden;opacity:0;mso-hide:all;'>{$safePreheader}</div>
    <table role='presentation' width='100%' cellpadding='0' cellspacing='0' style='background-color:#f1f5f9;padding:28px 16px;'>
        <tr>
            <td align='center'>
                <table role='presentation' width='100%' cellpadding='0' cellspacing='0' style='max-width:620px;background-color:#ffffff;border:1px solid #e2e8f0;border-radius:10px;overflow:hidden;box-shadow:0 2px 8px rgba(15,23,42,0.06);'>
                    <tr>
                        <td style='background-color:#008cba;background-image:linear-gradient(135deg,#008cba 0%,#006687 100%);padding:26px 28px;color:#ffffff;'>
                            <div style='font-size:11px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;color:#e0f2fe;margin-bottom:6px;'>
                                {$eyebrow}
                            </div>
                            <h1 style='margin:0 0 8px 0;font-size:22px;line-height:1.25;font-weight:700;color:#ffffff;'>
                                {$safeHeading}
                            </h1>
                            <div style='font-size:13px;color:#e0f2fe;'>
                                Submitted {$submittedAt}{$subtitleBadge}
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <td style='padding:24px 28px;'>
                            <p style='margin:0 0 18px 0;font-size:14px;line-height:1.5;color:#475569;'>
                                {$safeIntro}
                            </p>
                            <table role='presentation' width='100%' cellpadding='0' cellspacing='0' style='border-collapse:collapse;border:1px solid #e2e8f0;border-radius:8px;overflow:hidden;'>{$rowsHtml}
                            </table>

                            <div style='margin-top:18px;padding:14px 16px;background-color:#f8fafc;border:1px solid #e2e8f0;border-left:4px solid #008cba;border-radius:6px;'>
                                <div style='font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:#475569;margin-bottom:6px;'>
                                    {$safeCommentsLabel}
                                </div>
                                {$commentsHtml}
                            </div>

                            <div style='margin-top:24px;'>
                                {$replyButtonHtml}{$secondaryButtonHtml}
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <td style='background-color:#f8fafc;padding:16px 28px;border-top:1px solid #e2e8f0;font-size:12px;line-height:1.5;color:#64748b;'>
                            {$replyHintHtml}{$safeFooterSource}
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>";
    }

    private function formatJoinInstruments($rawInstruments)
    {
        if (empty($rawInstruments)) {
            return [];
        }

        $items = is_array($rawInstruments) ? $rawInstruments : [(string)$rawInstruments];
        $labels = [
            'baritone'     => 'Baritone',
            'bassClarinet' => 'Bass Clarinet',
            'bassoon'      => 'Bassoon',
            'clarinet'     => 'Clarinet',
            'flute'        => 'Flute',
            'frenchHorn'   => 'French Horn',
            'oboe'         => 'Oboe',
            'saxophone'    => 'Saxophone',
            'trombone'     => 'Trombone',
            'trumpet'      => 'Trumpet',
            'tuba'         => 'Tuba',
            'percussion'   => 'Percussion',
        ];

        $formatted = [];
        foreach ($items as $item) {
            $key = trim((string)$item);
            if ($key === '') {
                continue;
            }
            if (isset($labels[$key])) {
                $formatted[] = $labels[$key];
            } else {
                $spaced = preg_replace('/(?<!^)([A-Z])/', ' $1', $key);
                $formatted[] = ucwords(strtolower($spaced));
            }
        }

        return array_values(array_unique($formatted));
    }

    private function processSpam($joinArray)
    {
        // We've not gotten a lot of SPAM sent, but the times we've gotten it,
        // it's filled up the database with a lot of junk and hit the email limit.
        // 1. Prevent dups of the user who just tried to submit
        // 2. Check repeated submissions from the same IP or email
        // 3. Detect disposable email addresses
        // Return nothing if no spam submission is detected

        $email = isset($joinArray['txtEmail']) ? trim($joinArray['txtEmail']) : '';
        if ($email !== '') {
            if ($this->isDisposableEmail($email)) {
                $this->getKcb()->logWarning("Join application rejected: disposable email address", ['email' => $email]);
                return "Please use a valid email address.";
            }
            if ($this->getDb()->checkDupPendingUser($email)) {
                $this->getKcb()->logNotice("Join application rejected: duplicate pending submission", ['email' => $email]);
                return "Looks like you already submitted a request to join.";
            }
        }

        $ipAddress = $this->getUserIpAddr();
        if ($ipAddress !== '') {
            $recentRequests = $this->getDb()->checkRecentUser();
            foreach ($recentRequests as $record) {
                if ($record["ip_address"] === $ipAddress) {
                    $this->getKcb()->logNotice("Join application rejected: duplicate submission from recent IP", ['ip' => $ipAddress]);
                    return "A recent request from this IP address has already been submitted.";
                }
            }

            if ($this->getDb()->countRecentSubmissionsByIp($ipAddress, '1 HOUR') >= 4) {
                $this->getKcb()->logWarning("Join application rejected: IP rate limit exceeded (>4/hour)", ['ip' => $ipAddress]);
                return "Too many requests from this IP address. Please wait an hour and try again.";
            }
        }

        if ($email !== '' && $this->getDb()->countRecentSubmissionsByEmail($email, '1 DAY') >= 2) {
            $this->getKcb()->logWarning("Join application rejected: Email rate limit exceeded (>2/day)", ['email' => $email]);
            return "Too many requests using this email address. Please try again later.";
        }

        return null;
    }

    private function isDisposableEmail($email)
    {
        $blockedDomains = [
            'mailinator.com',
            '10minutemail.com',
            'trashmail.com',
            'tempmail.com',
            'guerrillamail.com',
            'yopmail.com',
            'fakeinbox.com',
            'dispostable.com',
            'maildrop.cc',
        ];

        $domain = strtolower(substr(strrchr($email, '@'), 1));
        return $domain !== false && in_array($domain, $blockedDomains, true);
    }

    private function getUserIpAddr()
    {
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $ipAddresses = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
            return trim($ipAddresses[0]);
        }

        return !empty($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
    }
}
