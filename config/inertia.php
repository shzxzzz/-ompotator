<?php

return [
    'ssr' => ['enabled' => false],
    'pages' => [
        'ensure_pages_exist' => true,
        'paths' => [resource_path('js/pages')],
        'extensions' => ['vue'],
    ],
    'history' => ['encrypt' => true],
    'devtools' => ['enabled' => false],
];
