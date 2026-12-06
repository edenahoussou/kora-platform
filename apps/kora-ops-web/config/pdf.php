<?php

return [
    'chrome_path' => env('BROWSERSHOT_CHROME_PATH', '/usr/bin/chromium'),
    'node_binary' => env('BROWSERSHOT_NODE_BINARY', '/usr/bin/node'),
    'npm_binary' => env('BROWSERSHOT_NPM_BINARY', '/usr/bin/npm'),
    'temp_dir' => storage_path('app/temp/chrome'),
    'home_dir' => env('BROWSERSHOT_HOME', storage_path('app/temp/chrome/home')),
    'timeout' => 60000,

    'common_args' => [
        '--no-sandbox',
        '--disable-setuid-sandbox',
        '--disable-dev-shm-usage',
        '--disable-gpu',
        '--no-first-run',
        '--no-zygote',
        '--headless',
        '--allow-running-insecure-content',
        '--ignore-certificate-errors',
    ],

    'profiles' => [
        // 80mm thermal ticket — narrow width, auto height
        'ticket' => [
            'paper_size' => [80, 297], // mm — width fixed, height generous (auto-paginates)
            'margins' => [0, 0, 0, 0],
            'window_size' => [302, 1200], // 80mm @ 96dpi ≈ 302px
            'device_scale_factor' => 2,
            'wait_until_network_idle' => true,
            'emulate_media' => 'print',
            'args' => [
                '--disable-web-security',
                '--disable-crash-reporter',
                '--font-render-hinting=medium',
                '--enable-font-antialiasing',
            ],
        ],

        // A4 portrait — manifeste frontière (OPS Mobile, mode téléphone :
        // remplace l'impression thermique 58 mm du P501). Marges de 10 mm.
        'manifest' => [
            'paper_size' => [210, 297], // mm — A4 portrait
            'margins' => [10, 10, 10, 10],
            'window_size' => [794, 1123], // A4 @ 96dpi
            'device_scale_factor' => 2,
            'wait_until_network_idle' => false,
            'emulate_media' => 'print',
            'args' => [
                '--disable-crash-reporter',
                '--font-render-hinting=medium',
                '--enable-font-antialiasing',
            ],
        ],

        // A4 paysage — manifeste passagers (web + OPS Mobile). Marges à 0 :
        // le bandeau navy et le filet gold saignent jusqu'aux bords.
        'manifest_a4' => [
            'paper_size' => [210, 297], // mm — A4, orienté paysage ci-dessous
            'landscape' => true,
            'margins' => [0, 0, 0, 0],
            'window_size' => [1123, 794], // A4 paysage @ 96dpi
            'device_scale_factor' => 2,
            'wait_until_network_idle' => false,
            'emulate_media' => 'print',
            'args' => [
                '--disable-crash-reporter',
                '--font-render-hinting=medium',
                '--enable-font-antialiasing',
            ],
        ],

        // A4 paysage — bordereau d’envoi Colis, deux volets séparables.
        // Marges à 0 : la feuille gère elle-même ses zones de sécurité.
        'parcel_label_a4' => [
            'paper_size' => [210, 297], // mm — A4, orienté paysage ci-dessous
            'landscape' => true,
            'margins' => [0, 0, 0, 0],
            'window_size' => [1123, 794], // A4 paysage @ 96dpi
            'device_scale_factor' => 2,
            'wait_until_network_idle' => false,
            'emulate_media' => 'print',
            'args' => [
                '--disable-crash-reporter',
                '--font-render-hinting=medium',
                '--enable-font-antialiasing',
            ],
        ],

        // A4 portrait — reçu Colis téléchargé depuis l’application passager.
        // Mêmes marges que la facture : le document est lu à l’écran et imprimé chez soi.
        'parcel_receipt_a4' => [
            'paper_size' => [210, 297],
            'margins' => [10, 10, 10, 10],
            'window_size' => [794, 1123],
            'device_scale_factor' => 2,
            'wait_until_network_idle' => false,
            'emulate_media' => 'print',
            'args' => [
                '--disable-crash-reporter',
                '--font-render-hinting=medium',
                '--enable-font-antialiasing',
            ],
        ],

        'invoice' => [
            'paper_size' => [210, 297],
            'margins' => [10, 10, 10, 10],
            'window_size' => [794, 1123],
            'device_scale_factor' => 2,
            'wait_until_network_idle' => false,
            'emulate_media' => 'print',
            'args' => [
                '--disable-crash-reporter',
                '--font-render-hinting=medium',
                '--enable-font-antialiasing',
            ],
        ],

        // A4 paysage — relevé de facturation mensuel entreprise, lecture
        // « relevé de banque ». Marges à 0 : bandeau navy + filet gold saignants.
        'statement' => [
            'paper_size' => [210, 297],
            'landscape' => true,
            'margins' => [0, 0, 0, 0],
            'window_size' => [1123, 794],
            'device_scale_factor' => 2,
            'wait_until_network_idle' => false,
            'emulate_media' => 'print',
            'args' => [
                '--disable-crash-reporter',
                '--font-render-hinting=medium',
                '--enable-font-antialiasing',
            ],
        ],
    ],
];
