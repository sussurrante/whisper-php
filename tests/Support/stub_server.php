<?php

// Router for `php -S`: a misbehaving model host, chosen by STUB_MODE. The real mirror can't do
// these (its files are the registry's), and the SDK must survive them.
//   redirect  302 to REDIRECT_TO exactly (any scheme); `redirect-same` appends the request URI.
//   big       200 with STUB_SIZE + 100 bytes: more than the registry says.
//   badrange  answers a ranged request with 206 and a Content-Range that doesn't start where asked.
$mode = getenv('STUB_MODE');
if ($mode === 'redirect') {
    header('Location: ' . getenv('REDIRECT_TO'), true, 302);
} elseif ($mode === 'redirect-same') {
    header('Location: ' . getenv('REDIRECT_TO') . $_SERVER['REQUEST_URI'], true, 302);
} elseif ($mode === 'big') {
    $n = (int) getenv('STUB_SIZE') + 100;
    header('Content-Length: ' . $n);
    echo str_repeat('a', $n);
} elseif ($mode === 'badrange') {
    if (isset($_SERVER['HTTP_RANGE'])) {
        http_response_code(206);
        header('Content-Range: bytes 0-99/' . getenv('STUB_SIZE'));
        header('Content-Length: 100');
        echo str_repeat('a', 100);
    } else {
        http_response_code(500);
    }
}
