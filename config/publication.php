<?php
declare(strict_types=1);

// Publication backend. Operator defaults reflect stores verified
// via GetProducts. An explicitly empty override blocks that store's preparation.
return [
    'status' => env('PUBLICATION_STATUS', 'active'),
    'operators' => [
        'CrazyFamily' => env('PUBLICATION_CRAZYFAMILY_OPERATOR_CODE', 'facl'),
        'OfertasImperdibles' => env('PUBLICATION_OFERTASIMPERDIBLES_OPERATOR_CODE', 'facl'),
        'Abizi' => env('PUBLICATION_ABIZI_OPERATOR_CODE', 'facl'),
    ],
];
