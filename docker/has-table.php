<?php

// Chiqish kodi 0 — jadval bor, 1 — yo'q.
$db = new PDO(
    'mysql:host=' . (getenv('DB_HOST') ?: 'db') . ';dbname=' . getenv('MYSQL_DATABASE'),
    getenv('MYSQL_USER'),
    getenv('MYSQL_PASSWORD')
);
$query = $db->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
$query->execute([$argv[1]]);

exit($query->fetchColumn() > 0 ? 0 : 1);
