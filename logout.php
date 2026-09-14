<?php
require_once __DIR__.'/config.php';
start_session();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit('Method Not Allowed'); }
verify_csrf_request();
$u = current_user();
if ($u) audit($u['id'], 'LOGOUT');
session_destroy();
header('Location: /login.php');
exit;
