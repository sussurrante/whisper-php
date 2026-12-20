<?php

// Router for `php -S`: answers every request with a 302 to REDIRECT_TO (another origin), as
// Hugging Face does towards its CDN. Used to prove the bearer token stays on the endpoint's origin.
header('Location: ' . getenv('REDIRECT_TO') . $_SERVER['REQUEST_URI'], true, 302);
