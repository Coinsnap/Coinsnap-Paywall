<?php return array(
    'root' => array(
        'name' => 'coinsnap/coinsnap-paywall',
        'pretty_version' => 'dev-main',
        'version' => 'dev-main',
        'reference' => '576f3c5675d12a770f5efb5f914b131f8d7c16b6',
        'type' => 'wordpress-plugin',
        'install_path' => __DIR__ . '/../../',
        'aliases' => array(),
        'dev' => true,
    ),
    'versions' => array(
        'coinsnap/coinsnap-core' => array(
            'pretty_version' => '1.3.0',
            'version' => '1.3.0.0',
            'reference' => 'fab99cea14484bde17b5f23e5f7e427d5b3a766a',
            'type' => 'library',
            'install_path' => __DIR__ . '/../coinsnap/coinsnap-core',
            'aliases' => array(),
            'dev_requirement' => false,
        ),
        'coinsnap/coinsnap-paywall' => array(
            'pretty_version' => 'dev-main',
            'version' => 'dev-main',
            'reference' => '576f3c5675d12a770f5efb5f914b131f8d7c16b6',
            'type' => 'wordpress-plugin',
            'install_path' => __DIR__ . '/../../',
            'aliases' => array(),
            'dev_requirement' => false,
        ),
    ),
);
