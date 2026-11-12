<?php
// Serve the official CSU seal from this app's own origin so it remains available to receipt exports.
$source = 'https://www.csu.edu.ph/img/csulogo.png';
$image = false;

if (function_exists('curl_init')) {
    $curl = curl_init($source);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_USERAGENT => 'StudentDocuFlow/1.0',
    ]);
    $response = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    if ($status === 200 && is_string($response) && str_starts_with($response, "\x89PNG\r\n\x1a\n")) {
        $image = $response;
    }
} else {
    $context = stream_context_create(['http' => [
        'timeout' => 10,
        'follow_location' => 1,
        'user_agent' => 'StudentDocuFlow/1.0',
    ]]);
    $response = @file_get_contents($source, false, $context);
    if (is_string($response) && str_starts_with($response, "\x89PNG\r\n\x1a\n")) {
        $image = $response;
    }
}

if ($image !== false) {
    header('Content-Type: image/png');
    header('Content-Length: ' . strlen($image));
    header('Cache-Control: public, max-age=86400');
    echo $image;
    exit;
}

// Keep the on-screen seal available if the PHP host cannot reach the CSU site.
header('Location: ' . $source, true, 302);
