<?php

// Only served on the disposable container's loopback interface.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
$body = file_get_contents('php://input');
file_put_contents('/tmp/media-requests', "$method $path ".strlen($body)."\n", FILE_APPEND | LOCK_EX);
header('ETag: "'.md5($body).'"');
http_response_code(200);
