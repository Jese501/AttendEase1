
<?php
$key = getenv('ATTENDEASE_APP_KEY');
$env = $_ENV['ATTENDEASE_APP_KEY'] ?? '';
$server = $_SERVER['ATTENDEASE_APP_KEY'] ?? '';

echo "GETENV: " . (strlen($key) >= 32 ? "AVAILABLE" : "MISSING") . "<br>";
echo "ENV: " . (strlen($env) >= 32 ? "AVAILABLE" : "MISSING") . "<br>";
echo "SERVER: " . (strlen($server) >= 32 ? "AVAILABLE" : "MISSING") . "<br>";
