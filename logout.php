<?php
require_once __DIR__.'/config.php';
start_session();
$u = current_user();
if ($u) audit($u['id'], 'LOGOUT');
session_destroy();
header('Location: /login.php');
exit;
