<?php
return [
    'instance_domain' => 'localhost:8000',
    'instance_name' => 'Leafole Social (local)',
    'base_url' => 'http://localhost:8000',
    'db_path' => __DIR__ . '/Database/sociverso.db',
    'token_ttl_days' => 30,
    'allow_registration' => true,
    'cors_origins' => ['http://localhost:5173', 'http://localhost:5174', 'http://localhost:8000'],
];
