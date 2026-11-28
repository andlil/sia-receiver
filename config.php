<?php
// Base configuration. All other settings are managed in the web interface.
return [
    'db_path'  => getenv('SIA_DB') ?: __DIR__ . '/data/sia-receiver.sqlite',
    'timezone' => getenv('SIA_TZ') ?: (getenv('TZ') ?: 'Europe/Stockholm'),
];
