<?php

declare(strict_types=1);

use App\Modules\Sync\Data\SyncOperationType;
use Symfony\Component\Yaml\Yaml;

require dirname(__DIR__).'/vendor/autoload.php';

$docsPath = dirname(__DIR__, 3).'/docs/mintlify';
$openApiPath = $docsPath.'/api/openapi.yaml';
$openApi = file_get_contents($openApiPath);

if ($openApi === false) {
    fwrite(STDERR, "Unable to read generated OpenAPI specification.\n");
    exit(1);
}

$openApi = preg_replace_callback(
    '/^(\s+example: )[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/mi',
    static fn (array $matches): string => $matches[1].'00000000-0000-4000-8000-000000000000',
    $openApi,
);
// Scribe evaluates datetime examples at generation time, which makes the spec
// differ on every run. Pin them to a stable value so the CI staleness check
// compares structure, not the clock.
$openApi = preg_replace_callback(
    '/^(\s+example: )\'?[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.?[0-9]+)?(?:Z|[+-][0-9]{2}:[0-9]{2})?\'?$/m',
    static fn (array $matches): string => $matches[1]."'2026-01-01T00:00:00+00:00'",
    $openApi,
);
$openApi = preg_replace_callback(
    '/^(\s*)example: [^\n]+\n(\s*)enum:\n((?:\s+- .*\n)+)/m',
    static function (array $matches): string {
        preg_match('/^\s+- (.+)$/m', $matches[3], $firstEnumValue);

        return $matches[1].'example: '.($firstEnumValue[1] ?? '')."\n".$matches[2].'enum:'."\n".$matches[3];
    },
    $openApi,
);
$openApi = preg_replace(
    '/^(\s+example: )(?:true|false)$/m',
    '$1false',
    $openApi,
);

// Bare `...` scalars are quoted to keep the output identical across YAML emitters.
$openApi = preg_replace('/^(\s+\S+: )\.\.\.$/m', "$1'...'", $openApi);

// Scribe rend `<<binary>>` en `application/octet-stream`. Tous les flux binaires
// du produit sont des PDF (billet, reçu Colis, bordereau) : on rétablit le type MIME.
$binaryPattern = '/^(\s+application\/)octet-stream(:\n\s+schema:\n\s+type: string\n\s+format: binary)$/m';
$normalizedOpenApi = preg_replace($binaryPattern, '$1pdf$2', $openApi);

if ($normalizedOpenApi === null || $normalizedOpenApi === $openApi) {
    fwrite(STDERR, "Unable to normalize the binary PDF responses in the OpenAPI specification.\n");
    exit(1);
}

$openApi = $normalizedOpenApi;

if (! str_contains($openApi, 'securitySchemes:')) {
    $openApi = preg_replace(
        '/^tags:\n/m',
        "components:\n  securitySchemes:\n    sanctum:\n      type: http\n      scheme: bearer\ntags:\n",
        $openApi,
        1,
    );
}

foreach (['quotes', 'holds'] as $resource) {
    $path = "/api/v1/bus/{$resource}";
    $nextPath = $resource === 'quotes' ? '/api/v1/bus/holds' : '/api/v1/bookings';
    $pattern = sprintf(
        '/(  %s:\n    post:\n.*?)(?=  [\'\"]?%s)/s',
        preg_quote($path, '/'),
        preg_quote($nextPath, '/'),
    );

    $openApi = preg_replace_callback(
        $pattern,
        static function (array $matches): string {
            if (str_contains($matches[1], "      security:\n")) {
                return $matches[1];
            }

            return rtrim($matches[1])."\n      security:\n        - sanctum: []\n";
        },
        $openApi,
        1,
    );
}

if ($openApi === null) {
    throw new RuntimeException('Unable to normalize generated OpenAPI specification.');
}

// La spec livrée ne contient que les opérations qu'une page de référence
// déclare dans son front-matter (`api: METHOD /path`). Un endpoint sans page
// naviguée reste dans la spec brute de Scribe mais n'atteint jamais Mintlify.
$navigation = json_decode(file_get_contents($docsPath.'/docs.json'), true, flags: JSON_THROW_ON_ERROR)['navigation'];
$spec = Yaml::parse($openApi, Yaml::PARSE_OBJECT_FOR_MAP);
$passengerOperations = [];
$passengerTags = [];

array_walk_recursive($navigation, static function (mixed $page) use ($docsPath, $spec, &$passengerOperations, &$passengerTags): void {
    if (! is_string($page) || ! str_starts_with($page, 'reference/')) {
        return;
    }

    $contents = file_get_contents($docsPath.'/'.$page.'.mdx');
    if ($contents === false) {
        throw new RuntimeException("Unable to read Mintlify reference page: {$page}");
    }

    if (! preg_match('/^---\R(.*?)\R---/s', $contents, $matches)) {
        return;
    }

    $api = Yaml::parse($matches[1])['api'] ?? null;
    if ($api === null) {
        return;
    }

    [$method, $path] = explode(' ', $api, 2);
    $method = strtolower($method);
    $operation = $spec->paths->{$path}->{$method} ?? throw new RuntimeException("OpenAPI operation not found for {$page}: {$api}");
    if (isset($passengerOperations[$path][$method])) {
        throw new RuntimeException("Duplicate Mintlify reference operation: {$api}");
    }

    $passengerOperations[$path][$method] = true;
    foreach ($operation->tags ?? [] as $tag) {
        $passengerTags[$tag] = true;
    }
});

if ($passengerOperations === []) {
    throw new RuntimeException('No passenger operations found in the Mintlify navigation.');
}

$spec->info->title = 'KORA API Passager';
$spec->info->description = 'API REST V1 de l’application mobile passager KORA : Bus et Colis.';
$spec->servers = [
    ['url' => 'https://staging.koraexpress.app', 'description' => 'Staging'],
    ['url' => 'https://prod.koraexpress.app', 'description' => 'Production'],
];
$spec->paths = (object) array_intersect_key((array) $spec->paths, $passengerOperations);
foreach ($spec->paths as $path => $item) {
    $spec->paths->{$path} = (object) array_intersect_key((array) $item, $passengerOperations[$path] + ['parameters' => true]);
}
$spec->tags = array_values(array_filter($spec->tags, static fn (object $tag): bool => isset($passengerTags[$tag->name])));

// Scribe ajoute parfois un requestBody aux GET (paramètres de requête mal
// classés). Un GET ne doit pas exposer de corps de requête dans le contrat :
// les propriétés du schéma deviennent des paramètres de query.
foreach ($spec->paths as $item) {
    foreach ($item as $method => $operation) {
        if ($method !== 'get' || ! is_object($operation) || ! isset($operation->requestBody)) {
            continue;
        }

        $schema = $operation->requestBody->content->{'application/json'}->schema ?? null;
        if (is_object($schema) && isset($schema->properties)) {
            $required = is_array($schema->required ?? null) ? $schema->required : [];
            $parameters = is_array($operation->parameters ?? null) ? $operation->parameters : [];
            $existing = array_column(array_filter($parameters, 'is_array'), 'name');

            foreach ($schema->properties as $name => $property) {
                if (! is_object($property) || in_array($name, $existing, true)) {
                    continue;
                }

                $parameters[] = [
                    'name' => $name,
                    'in' => 'query',
                    'required' => in_array($name, $required, true),
                    'schema' => $property,
                ];
            }

            $operation->parameters = $parameters;
        }

        unset($operation->requestBody);
    }
}

// Scribe omet la réponse 401 sur certaines opérations protégées. Le contrat
// exposé aux intégrateurs doit toujours distinguer « non authentifié » de
// « non autorisé », donc on réutilise un 401 canonique déjà généré.
$canonicalUnauthorized = null;
foreach ($spec->paths as $item) {
    foreach ($item as $method => $operation) {
        if (! is_object($operation) || ! in_array($method, ['get', 'post', 'delete', 'put', 'patch'], true)) {
            continue;
        }

        if (isset($operation->responses->{'401'})) {
            $canonicalUnauthorized = clone $operation->responses->{'401'};

            break 2;
        }
    }
}

foreach ($spec->paths as $item) {
    foreach ($item as $method => $operation) {
        if (! is_object($operation) || ! in_array($method, ['get', 'post', 'delete', 'put', 'patch'], true)) {
            continue;
        }

        $security = $operation->security ?? $spec->security ?? [];
        if ((array) $security === [] || ! isset($operation->responses->{'403'})) {
            continue;
        }

        if (isset($operation->responses->{'401'})) {
            continue;
        }

        $operation->responses->{'401'} = $canonicalUnauthorized !== null
            ? clone $canonicalUnauthorized
            : clone $operation->responses->{'403'};
    }
}

// Scribe documente parfois un contenu sur un 204. Un 204 ne transporte pas de
// corps HTTP ; retirer ce contenu garde le contrat conforme au protocole.
foreach ($spec->paths as $item) {
    foreach ($item as $operation) {
        if (! is_object($operation) || ! isset($operation->responses->{'204'})) {
            continue;
        }

        unset($operation->responses->{'204'}->content);
    }
}

// Certaines annotations Scribe annoncent un message 403 métier alors que
// l’exception d’autorisation Laravel renvoie le message générique. Aligner le
// contrat sur la réponse réellement observée.
foreach ($spec->paths as $item) {
    foreach ($item as $method => $operation) {
        if (! is_object($operation) || ! isset($operation->responses->{'403'})) {
            continue;
        }

        $media = $operation->responses->{'403'}->content->{'application/json'} ?? null;
        $schema = is_object($media) ? ($media->schema ?? null) : null;
        if (! is_object($schema)) {
            continue;
        }

        if (isset($schema->example->message)) {
            $schema->example->message = 'This action is unauthorized.';
        }

        if (isset($schema->properties->message->example)) {
            $schema->properties->message->example = 'This action is unauthorized.';
        }
    }
}

// Scribe ne fournit pas toujours d’exemple de corps de requête alors qu’il
// expose les exemples de chaque champ. Recomposer un exemple depuis le schéma
// garde les requêtes documentées sans ajouter de données arbitraires.
$exampleFromSchema = static function (object $schema) use (&$exampleFromSchema): mixed {
    if (property_exists($schema, 'example')) {
        return $schema->example;
    }

    if (isset($schema->properties)) {
        $example = new stdClass;
        $hasValue = false;
        foreach ($schema->properties as $name => $property) {
            if (! is_object($property)) {
                continue;
            }

            $value = $exampleFromSchema($property);
            if ($value !== null) {
                $example->{$name} = $value;
                $hasValue = true;
            }
        }

        return $hasValue ? $example : null;
    }

    if (isset($schema->items) && is_object($schema->items)) {
        $value = $exampleFromSchema($schema->items);

        return $value === null ? [] : [$value];
    }

    if (isset($schema->oneOf) && is_array($schema->oneOf)) {
        foreach ($schema->oneOf as $branch) {
            if (! is_object($branch)) {
                continue;
            }

            $value = $exampleFromSchema($branch);
            if ($value !== null) {
                return $value;
            }
        }
    }

    return null;
};

foreach ($spec->paths as $item) {
    foreach ($item as $method => $operation) {
        if (! is_object($operation) || ! in_array($method, ['get', 'post', 'delete', 'put', 'patch'], true)) {
            continue;
        }

        $media = $operation->requestBody->content->{'application/json'} ?? null;
        if (! is_object($media) || isset($media->example) || isset($media->examples)) {
            continue;
        }

        $schema = $media->schema ?? null;
        if (! is_object($schema)) {
            continue;
        }

        $example = $exampleFromSchema($schema);
        if ($example !== null) {
            $media->example = $example;
        }
    }
}

// Même correction pour les réponses 200/201 dont le contenu JSON n’a pas
// d’exemple de premier niveau (notamment les réponses en oneOf).
foreach ($spec->paths as $item) {
    foreach ($item as $method => $operation) {
        if (! is_object($operation) || ! in_array($method, ['get', 'post', 'delete', 'put', 'patch'], true)) {
            continue;
        }

        foreach ($operation->responses ?? [] as $status => $response) {
            if (! in_array((int) $status, [200, 201], true) || ! is_object($response)) {
                continue;
            }

            $media = $response->content->{'application/json'} ?? null;
            if (! is_object($media) || isset($media->example) || isset($media->examples)) {
                continue;
            }

            $schema = $media->schema ?? null;
            if (! is_object($schema)) {
                continue;
            }

            $example = $exampleFromSchema($schema);
            if ($example !== null) {
                $media->example = $example;
            }
        }
    }
}

// Scribe génère les réponses en schémas inline. Conserver les schémas nommés
// exposés aux intégrateurs, dans un fichier stable pour que la régénération
// OpenAPI ne les supprime pas et que le contrôle CI reste déterministe.
$schemasPath = dirname(__DIR__).'/scripts/openapi-schemas.yaml';
if (is_file($schemasPath)) {
    $schemas = Yaml::parseFile($schemasPath, Yaml::PARSE_OBJECT_FOR_MAP);
    $spec->components->schemas = $schemas->schemas ?? new stdClass;

    // Certains FormRequest combinent règles dynamiques et annotations Scribe :
    // leur corps n’est pas généré. Le fixture fournit alors le contrat explicite.
    foreach ($schemas->requestBodies ?? [] as $path => $methods) {
        if (! isset($spec->paths->{$path}) || ! is_object($methods)) {
            continue;
        }

        foreach ($methods as $method => $requestBody) {
            $operation = $spec->paths->{$path}->{$method} ?? null;
            if (is_object($operation)) {
                $operation->requestBody = $requestBody;
            }
        }
    }
}

// Scribe infers non-null types from individual examples. Share the resource contract on private reads only.
foreach (['/api/v1/parcels', '/api/v1/parcels/{uuid}'] as $path) {
    $data = $spec->paths->{$path}->get->responses->{'200'}->content->{'application/json'}->schema->properties->data;
    $fields = ($data->items ?? $data)->properties;
    foreach (['timeline', 'last_seen_city', 'active_payment'] as $field) {
        $fields->{$field} = $spec->components->schemas->Parcel->properties->{$field};
    }
}

// Keep the standard domestic example independent of optional catalogue and departure data.
foreach (['/api/v1/parcels/quote', '/api/v1/parcels'] as $path) {
    $media = $spec->paths->{$path}->post->requestBody->content->{'application/json'};
    $schema = $media->schema;
    $schema->required = array_values(array_diff($schema->required, ['itinerary_departure_uuids']));
    $example = [
        'deposit_hub_uuid' => '00000000-0000-4000-8000-000000000002',
        'destination_hub_uuid' => '00000000-0000-4000-8000-000000000003',
        'weight_grams' => 5000,
    ];
    if ($path === '/api/v1/parcels') {
        $example += [
            'idempotency_key' => '00000000-0000-4000-8000-000000000099',
            'sender_name' => 'Expéditeur Exemple',
            'recipient_name' => 'Destinataire Exemple',
            'recipient_phone' => '+22900000001',
            'contents' => 'Documents',
        ];
    }
    foreach ($example as $field => $value) {
        $schema->properties->{$field}->example = $value;
    }
    $schema->properties->goods_category->description = 'Code actif du catalogue de biens pour un envoi international. Omettre pour cet exemple national.';
    unset($schema->properties->goods_category->example);
    $media->example = (object) $example;
}

foreach ([
    '/api/v1/parcels/tracking/{reference}' => '^KC-[0-9]{8}-[0-9]{5}$',
    '/api/v1/parcels/shared/{token}' => '^[A-Za-z0-9]{48}$',
] as $path => $pattern) {
    $spec->paths->{$path}->parameters[0]->schema->pattern = $pattern;
}

foreach (['receipt', 'label'] as $document) {
    $path = '/api/v1/parcels/{parcel_uuid}/'.$document.'.pdf';
    $download = $spec->paths->{$path}->get->responses->{'200'};
    $download->headers ??= new stdClass;
    $download->headers->{'Content-Disposition'} = [
        'description' => 'Téléchargement en pièce jointe avec le nom du fichier PDF.',
        'schema' => ['type' => 'string'],
    ];
    $download->headers->{'Cache-Control'} = [
        'description' => 'Document privé à ne pas mettre en cache.',
        'schema' => ['type' => 'string', 'example' => 'private, no-store'],
    ];
}

// Scribe infers string items from the array annotation despite the nested request rules.
$sync = $spec->paths->{'/api/v1/ops/sync/batches'}->post;
$operations = $sync->requestBody->content->{'application/json'}->schema->properties->operations;
$operations->minItems = 1;
$operations->maxItems = 200;
$operations->items = [
    'type' => 'object',
    'required' => ['operation_uuid', 'operation_type', 'local_recorded_at', 'payload'],
    'properties' => [
        'operation_uuid' => ['type' => 'string', 'format' => 'uuid'],
        'operation_type' => ['type' => 'string', 'enum' => array_column(SyncOperationType::cases(), 'value')],
        'local_recorded_at' => ['type' => 'string', 'format' => 'date-time'],
        'payload' => ['type' => 'object', 'additionalProperties' => true],
    ],
];

foreach ([
    'status' => $spec->paths->{'/api/v1/ops/bookings/{reservation_uuid}'}->get,
    'sold-tickets' => $spec->paths->{'/api/v1/ops/bookings/{reservation_uuid}/tickets'}->get,
    'sold-pdf' => $spec->paths->{'/api/v1/ops/tickets/{ticket_uuid}/pdf'}->get,
    'manifest' => $spec->paths->{'/api/v1/ops/parcels/departures/{departure_uuid}/manifest'}->get,
    'scan' => $spec->paths->{'/api/v1/ops/parcels/departures/{departure_uuid}/scan'}->post,
    'sync' => $sync,
] as $action => $operation) {
    foreach ($operation->parameters as $header) {
        if ($header->name === 'X-Terminal-Serial') {
            $header->required = true;
            $header->description = 'Numéro de série du terminal associé à la session OPS.';
        }
    }

    if ($action === 'scan') {
        $media = $operation->requestBody->content->{'application/json'};
        foreach (['stop_uuid' => '002', 'operation_uuid' => '099'] as $key => $suffix) {
            $media->example->{$key} = '00000000-0000-4000-8000-000000000'.$suffix;
            $media->schema->properties->{$key}->example = $media->example->{$key};
        }
    }
}

$normalizedOpenApi = Yaml::dump($spec, 20, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE | Yaml::DUMP_OBJECT_AS_MAP);

if (file_put_contents($openApiPath, $normalizedOpenApi) === false) {
    fwrite(STDERR, "Unable to write the Mintlify OpenAPI specification.\n");
    exit(1);
}
