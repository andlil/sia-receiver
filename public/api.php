<?php
declare(strict_types=1);
require dirname(__DIR__) . '/lib/bootstrap.php';
header('Content-Type: application/json');
$all = !empty($_GET['all']);
echo json_encode([
    // Newest event the log would show (periodic tests excluded unless all=1).
    'last_id'  => (int) Db::val('SELECT MAX(id) FROM events e' . ($all ? '' : ' WHERE ' . Events::notKeepaliveSql())),
    'receiver' => Web::processStatus('receiver_status')['alive'],
    'worker'   => Web::processStatus('worker_status')['alive'],
]);
