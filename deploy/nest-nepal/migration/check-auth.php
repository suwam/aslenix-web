<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$config = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$request = curl_init($config['supabase_url'] . '/auth/v1/settings');
curl_setopt_array($request, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT => 12,
    CURLOPT_HTTPHEADER => ['apikey: ' . $config['publishable_key']],
]);
$received = curl_exec($request);
$status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
curl_close($request);
if ($received === false || $status !== 200) {
    fwrite(STDERR, "Nest Nepal could not verify the existing Supabase sign-in service. HTTP $status\n");
    exit(1);
}
echo "Nest Nepal reached the existing Supabase sign-in service.\n";
