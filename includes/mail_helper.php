<?php
use PHPMailer\PHPMailer\PHPMailer;

function logEmail(?int $donorId, ?int $transactionId, string $email, string $type, string $status, ?string $error = null): void
{
    try {
        $db = getApplicationDB();
        $stmt = $db->prepare(
            'INSERT INTO email_logs (donor_id, transaction_id, recipient_email, email_type, status, error_message)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        if (!$stmt) {
            throw new RuntimeException($db->error);
        }

        $errorMessage = $error !== null
            ? (function_exists('mb_substr') ? mb_substr($error, 0, 255) : substr($error, 0, 255))
            : null;
        if (!$stmt->bind_param('iissss', $donorId, $transactionId, $email, $type, $status, $errorMessage)
            || !$stmt->execute()) {
            throw new RuntimeException('Unable to write email log: ' . $stmt->error);
        }
        $stmt->close();
    } catch (Throwable $e) {
        error_log('Unable to write email log: ' . $e->getMessage());
    }
}

function sendThankYouEmail($toEmail, $toName, $amount, $campaignTitle, $transactionCode, $donorId = null, $transactionId = null): bool
{
    $mail = null;
    $donorId = $donorId !== null ? (int)$donorId : null;
    $transactionId = $transactionId !== null ? (int)$transactionId : null;
    $email = (string)$toEmail;

    try {
        $autoloadPath = __DIR__ . '/../vendor/autoload.php';
        if (!is_file($autoloadPath)) {
            throw new RuntimeException('PHPMailer is not installed. Run composer install before deployment.');
        }
        require_once $autoloadPath;

        $configPaths = [
            __DIR__ . '/../config/mailer.php',
            __DIR__ . '/../config/config.php',
            __DIR__ . '/../config.php',
        ];
        $configPath = null;
        foreach ($configPaths as $path) {
            if (is_file($path)) {
                $configPath = $path;
                break;
            }
        }
        if ($configPath === null) {
            throw new RuntimeException('SMTP configuration file is missing.');
        }

        $config = require $configPath;
        if (!is_array($config)
            || !isset($config['SMTP_USER'], $config['SMTP_PASS'])
            || !is_string($config['SMTP_USER'])
            || !is_string($config['SMTP_PASS'])
            || trim($config['SMTP_USER']) === ''
            || trim($config['SMTP_PASS']) === '') {
            throw new RuntimeException('SMTP_USER or SMTP_PASS is missing or invalid in the SMTP configuration file.');
        }

        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host       = 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = trim($config['SMTP_USER']);
        $mail->Password   = preg_replace('/\s+/', '', $config['SMTP_PASS']);
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = 587;
        $mail->CharSet    = 'UTF-8';

        $mail->setFrom($mail->Username, 'VinaCapital Foundation');
        $mail->addAddress($email, (string)$toName);
        $mail->isHTML(true);
        $mail->Subject = 'Donation confirmation - Thank you!';

        $safeName = htmlspecialchars((string)$toName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeCode = htmlspecialchars((string)$transactionCode, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeCampaign = htmlspecialchars((string)$campaignTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $formattedAmount = number_format((float)$amount, 0, '.', ',') . ' VND';
        $campaignText = $safeCampaign !== ''
            ? "to the <strong>$safeCampaign</strong> campaign"
            : 'to our fund';

        $mail->Body = "
            <div style='font-family: Arial, sans-serif; line-height: 1.6; color: #333;'>
                <h2 style='color: #d9534f;'>Thank you for your generosity!</h2>
                <p>Dear <strong>$safeName</strong>,</p>
                <p>VinaCapital Foundation sincerely thanks you for donating <strong>$formattedAmount</strong> $campaignText.</p>
                <div style='background-color: #f9f9f9; padding: 15px; border-left: 4px solid #5cb85c; margin: 20px 0;'>
                    <h3 style='margin-top: 0;'>Electronic Receipt Details</h3>
                    <ul style='list-style: none; padding: 0;'>
                        <li><strong>Transaction code:</strong> $safeCode</li>
                        <li><strong>Amount:</strong> $formattedAmount</li>
                        <li><strong>Confirmation date:</strong> " . date('Y-m-d H:i:s') . "</li>
                    </ul>
                </div>
                <p>Your contribution makes a meaningful difference and helps create positive change in the community.</p>
                <br>
                <p>Best regards,<br><strong>VinaCapital Foundation Team</strong></p>
            </div>
        ";

        $mail->send();
        logEmail($donorId, $transactionId, $email, 'thank_you', 'sent');
        return true;
    } catch (Throwable $e) {
        error_log('Unable to send thank-you email: ' . $e->getMessage());
        $detail = $e->getMessage();
        if ($mail instanceof PHPMailer && $mail->ErrorInfo !== '') {
            error_log('PHPMailer: ' . $mail->ErrorInfo);
            $detail = $mail->ErrorInfo;
        }
        logEmail($donorId, $transactionId, $email, 'thank_you', 'failed', $detail);
        return false;
    }
}
