<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/db.php';

$options = getopt('', ['name:', 'email:']);
$name = trim((string)($options['name'] ?? ''));
$email = strtolower(trim((string)($options['email'] ?? '')));
if (text_length_for_cli($name) < 2 || text_length_for_cli($name) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
    fwrite(STDERR, "Usage: php bin/provision_admin.php --name=\"Administrator name\" --email=admin@example.edu\n");
    exit(2);
}
$appKey = getenv('ATTENDEASE_APP_KEY');
if ($appKey === false || strlen($appKey) < 32) {
    fwrite(STDERR, "Set ATTENDEASE_APP_KEY to a random value of at least 32 characters before provisioning.\n");
    exit(2);
}

function text_length_for_cli(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

try {
    $pdo = db();
    if ((int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin' AND is_active=1")->fetchColumn() > 0) {
        throw new RuntimeException('An active administrator already exists. Use the account security settings to manage administrator access.');
    }

    $temporaryPassword = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    $pdo->beginTransaction();
    $insert = $pdo->prepare("INSERT INTO users (full_name,email,password_hash,role,is_active) VALUES (?,?,?,'admin',1)");
    $insert->execute([$name, $email, password_hash($temporaryPassword, PASSWORD_DEFAULT)]);
    $pdo->commit();

    fwrite(STDOUT, "Administrator account provisioned for {$email}.\n");
    fwrite(STDOUT, "One-time initial password: {$temporaryPassword}\n");
    fwrite(STDOUT, "Sign in and change this password from Profile & security. Store it securely until then.\n");
} catch (Throwable $error) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Administrator provisioning failed: ' . $error->getMessage() . "\n");
    exit(1);
}
