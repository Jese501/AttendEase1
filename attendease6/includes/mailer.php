<?php
declare(strict_types=1);

function attendease_mail_configured(): bool
{
    $host = trim((string)(getenv('ATTENDEASE_SMTP_HOST') ?: ''));
    $port = filter_var(getenv('ATTENDEASE_SMTP_PORT'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    $encryption = strtolower(trim((string)(getenv('ATTENDEASE_SMTP_ENCRYPTION') ?: '')));
    $username = (string)(getenv('ATTENDEASE_SMTP_USERNAME') ?: '');
    $password = (string)(getenv('ATTENDEASE_SMTP_PASSWORD') ?: '');
    $from = trim((string)(getenv('ATTENDEASE_MAIL_FROM') ?: ''));
    return preg_match('/^[A-Za-z0-9.-]{1,253}$/D', $host) === 1
        && $port !== false
        && in_array($encryption, ['tls', 'ssl'], true)
        && $username !== ''
        && $password !== ''
        && filter_var($from, FILTER_VALIDATE_EMAIL) !== false;
}

function smtp_expect_reply($socket, array $acceptedCodes): string
{
    $response = '';
    $replyCode = null;
    do {
        $line = fgets($socket, 2048);
        if ($line === false) {
            throw new RuntimeException('The SMTP server closed the connection unexpectedly.');
        }
        $response .= $line;
        if (preg_match('/^(\d{3})([ -])/', $line, $matches) !== 1) {
            throw new RuntimeException('The SMTP server returned an invalid response.');
        }
        $replyCode ??= (int)$matches[1];
        if ($replyCode !== (int)$matches[1]) {
            throw new RuntimeException('The SMTP server returned an inconsistent response.');
        }
        $moreLines = $matches[2] === '-';
    } while ($moreLines);

    if (!in_array($replyCode, $acceptedCodes, true)) {
        throw new RuntimeException('The SMTP server rejected a mail-delivery command.');
    }
    return $response;
}

function smtp_command($socket, string $command, array $acceptedCodes): string
{
    $data = $command . "\r\n";
    $offset = 0;
    while ($offset < strlen($data)) {
        $written = fwrite($socket, substr($data, $offset));
        if ($written === false || $written === 0) {
            throw new RuntimeException('Could not write to the SMTP server.');
        }
        $offset += $written;
    }
    return smtp_expect_reply($socket, $acceptedCodes);
}

function send_attendease_email(string $recipient, string $subject, string $body): void
{
    if (!attendease_mail_configured()) {
        throw new RuntimeException('SMTP email delivery is not configured.');
    }
    if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false || strpbrk($subject, "\r\n") !== false) {
        throw new RuntimeException('The email message contains invalid address or subject data.');
    }

    $host = trim((string)getenv('ATTENDEASE_SMTP_HOST'));
    $port = (int)getenv('ATTENDEASE_SMTP_PORT');
    $encryption = strtolower(trim((string)getenv('ATTENDEASE_SMTP_ENCRYPTION')));
    $username = (string)getenv('ATTENDEASE_SMTP_USERNAME');
    $password = (string)getenv('ATTENDEASE_SMTP_PASSWORD');
    $from = trim((string)getenv('ATTENDEASE_MAIL_FROM'));
    $timeout = filter_var(getenv('ATTENDEASE_SMTP_TIMEOUT'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 3, 'max_range' => 30]]);
    $timeout = $timeout === false ? 10 : $timeout;
    $transport = $encryption === 'ssl' ? 'ssl://' : 'tcp://';
    $context = stream_context_create(['ssl' => [
        'verify_peer' => true,
        'verify_peer_name' => true,
        'peer_name' => $host,
        'allow_self_signed' => false,
    ]]);
    $errorCode = 0;
    $errorMessage = '';
    $socket = @stream_socket_client($transport . $host . ':' . $port, $errorCode, $errorMessage, $timeout, STREAM_CLIENT_CONNECT, $context);
    if (!is_resource($socket)) {
        throw new RuntimeException('Could not connect to the configured SMTP service.');
    }

    stream_set_timeout($socket, $timeout);
    try {
        smtp_expect_reply($socket, [220]);
        $helo = trim((string)(getenv('ATTENDEASE_SMTP_HELO') ?: 'localhost'));
        if (preg_match('/^[A-Za-z0-9.-]{1,253}$/D', $helo) !== 1) {
            $helo = 'localhost';
        }
        smtp_command($socket, 'EHLO ' . $helo, [250]);
        if ($encryption === 'tls') {
            smtp_command($socket, 'STARTTLS', [220]);
            if (stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                throw new RuntimeException('Could not establish TLS with the SMTP service.');
            }
            smtp_command($socket, 'EHLO ' . $helo, [250]);
        }
        smtp_command($socket, 'AUTH LOGIN', [334]);
        smtp_command($socket, base64_encode($username), [334]);
        smtp_command($socket, base64_encode($password), [235]);
        smtp_command($socket, 'MAIL FROM:<' . $from . '>', [250]);
        smtp_command($socket, 'RCPT TO:<' . $recipient . '>', [250, 251]);
        smtp_command($socket, 'DATA', [354]);

        $normalizedBody = str_replace(["\r\n", "\r"], "\n", $body);
        $normalizedBody = preg_replace('/^\./m', '..', $normalizedBody) ?? $normalizedBody;
        $message = 'From: AttendEase <' . $from . ">\r\n"
            . 'To: <' . $recipient . ">\r\n"
            . 'Subject: ' . $subject . "\r\n"
            . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n"
            . str_replace("\n", "\r\n", $normalizedBody) . "\r\n.\r\n";
        $offset = 0;
        while ($offset < strlen($message)) {
            $written = fwrite($socket, substr($message, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Could not send the email message to the SMTP service.');
            }
            $offset += $written;
        }
        smtp_expect_reply($socket, [250]);
        @fwrite($socket, "QUIT\r\n");
    } finally {
        fclose($socket);
    }
}
