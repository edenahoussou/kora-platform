<?php

use Symfony\Component\Yaml\Yaml;

function parcelOpenApiExample(array $media): mixed
{
    $example = $media['example'] ?? $media['schema']['example'] ?? null;

    if ($example !== null) {
        return $example;
    }

    // Scribe décrit chaque variante d'une réponse multi-cas (les cinq 409
    // Colis) dans un oneOf : l'exemple est porté par la variante.
    foreach ($media['schema']['oneOf'] ?? [] as $variant) {
        if (($variant['example'] ?? null) !== null) {
            return $variant['example'];
        }
    }

    return null;
}

it('publishes a complete and non-leaking OpenAPI contract for every parcel client operation', function (): void {
    $path = base_path('../../docs/mintlify/api/openapi.yaml');
    expect($path)->toBeFile();

    $spec = Yaml::parseFile($path);
    expect($spec['openapi'])->toBe('3.0.3')
        ->and($spec['info']['title'])->toContain('KORA')
        ->and($spec['paths'])->toBeArray()
        ->and($spec['components']['schemas'])->toHaveKeys(['Parcel', 'Payment', 'Error', 'ValidationError']);

    $expected = [
        '/api/v1/parcels',
        '/api/v1/parcels/routes',
        '/api/v1/parcels/quote',
        '/api/v1/parcels/tracking/{reference}',
        '/api/v1/parcels/shared/{token}',
        '/api/v1/parcels/{uuid}',
        '/api/v1/parcels/{parcel_uuid}/cancel',
        '/api/v1/parcels/{parcel_uuid}/share',
        '/api/v1/parcels/{parcel_uuid}/incidents',
        '/api/v1/parcels/{parcel_uuid}/documents',
        '/api/v1/parcels/{parcel_uuid}/receipt.pdf',
        '/api/v1/parcels/{parcel_uuid}/label.pdf',
        '/api/v1/parcels/{parcel_uuid}/payment-methods',
        '/api/v1/parcels/{parcel_uuid}/payments',
        '/api/v1/parcels/{parcel_uuid}/payments/{uuid}',
        '/api/v1/parcels/{parcel_uuid}/payments/{payment_uuid}/verify',
    ];

    foreach ($expected as $pathItem) {
        expect($spec['paths'])->toHaveKey($pathItem);
    }

    $operations = [];
    foreach ($expected as $pathItem) {
        preg_match_all('/\{([^}]+)\}/', $pathItem, $variables);
        $pathParameters = $spec['paths'][$pathItem]['parameters'] ?? [];
        foreach ($spec['paths'][$pathItem] as $method => $operation) {
            if (! is_array($operation) || ! in_array($method, ['get', 'post', 'delete', 'put', 'patch'], true)) {
                continue;
            }
            $operations[] = [$pathItem, $method, $operation];

            $parameters = array_merge($pathParameters, $operation['parameters'] ?? []);
            $names = array_column(array_filter($parameters, fn (array $parameter): bool => ($parameter['in'] ?? null) === 'path'), 'name');
            foreach ($variables[1] as $variable) {
                expect($names)->toContain($variable);
            }

            $security = $operation['security'] ?? $spec['security'] ?? [];
            if ($security !== []) {
                expect($operation['responses'])->toHaveKey(401)
                    ->and($operation['responses'])->toHaveKey(403);
            }

            if ($method === 'get') {
                expect($operation)->not->toHaveKey('requestBody');
            }

            if (isset($operation['requestBody'])) {
                $media = $operation['requestBody']['content']['application/json'] ?? null;
                expect($media)->not->toBeNull();
                if ($media !== null) {
                    $hasExample = parcelOpenApiExample($media) !== null || ($media['examples'] ?? []) !== [];
                    expect($hasExample)->toBeTrue();
                }
            }
        }
    }

    $tracking = $spec['paths']['/api/v1/parcels/tracking/{reference}']['get'];
    $media = $tracking['responses'][200]['content']['application/json'];
    $example = parcelOpenApiExample($media)['data'];
    expect(array_keys($example))->toBe([
        'reference', 'status', 'origin', 'destination', 'weight_grams',
        'withdraw_by', 'eta', 'last_event_at', 'timeline',
    ])->and($example)->not->toHaveKey('sender_name')
        ->not->toHaveKey('recipient_name')
        ->not->toHaveKey('sender_phone')
        ->not->toHaveKey('recipient_phone')
        ->not->toHaveKey('contents')
        ->not->toHaveKey('handoff_code')
        ->not->toHaveKey('share_hash')
        ->not->toHaveKey('provider_payload');

    foreach ($operations as [$pathItem, $method, $operation]) {
        foreach ($operation['responses'] ?? [] as $status => $response) {
            $code = (int) $status;
            $media = $response['content']['application/json'] ?? null;

            // Les deux endpoints PDF servent un flux binaire : la 200 est décrite
            // en application/pdf, sans exemple JSON.
            $pdf = $response['content']['application/pdf'] ?? null;
            if (in_array($code, [200, 201], true) && $media === null && is_array($pdf)) {
                expect($pdf['schema'] ?? [])->not->toBe([]);

                continue;
            }

            if (in_array($code, [200, 201], true)) {
                expect($media)->not->toBeNull()
                    ->and($media['schema'] ?? [])->not->toBe([])
                    ->and(parcelOpenApiExample($media) !== null || ($media['examples'] ?? []) !== [])->toBeTrue();
                if (($media['examples'] ?? []) !== []) {
                    foreach ($media['examples'] as $entry) {
                        expect($entry['value'] ?? null)->not->toBeEmpty();
                    }
                }
            }

            if ($code === 204) {
                expect($response)->not->toHaveKey('content');
            }

            if (in_array($code, [401, 403, 404, 409, 422, 429], true)) {
                expect($media)->not->toBeNull();
                if ($media === null) {
                    continue;
                }
                $error = parcelOpenApiExample($media);
                expect($error)->toBeArray();
                // Les PDF Colis documentent un refus métier typé : error.code + error.message.
                $message = $error['message'] ?? $error['error']['message'] ?? null;
                expect($message)->not->toBeNull()->not->toBe('');
                if ($code === 422 && str_ends_with($pathItem, '.pdf')) {
                    expect($error['error']['code'] ?? null)->toBeString()->not->toBe('');
                }
                if ($code === 401) {
                    expect($message)->toBe('Unauthenticated.');
                }
                if ($code === 403) {
                    expect($message)->toBe('This action is unauthorized.');
                }
            }
        }
    }

    $pay = $spec['paths']['/api/v1/parcels/{parcel_uuid}/payments']['post'];
    expect($pay['responses'])->toHaveKeys([200, 201, 409, 422, 429])
        ->and($pay['requestBody']['content']['application/json']['schema']['properties']['method']['enum'])
        ->toBe(['mobile_money', 'card', 'wallet']);

    $verify = $spec['paths']['/api/v1/parcels/{parcel_uuid}/payments/{payment_uuid}/verify']['post'];
    expect($verify['responses'])->toHaveKey(422)
        ->and($verify['responses'])->not->toHaveKey(409);

    $documentPath = $spec['paths']['/api/v1/parcels/{parcel_uuid}/documents'];
    $documents = $documentPath['get'];
    $documentParameters = array_merge($documentPath['parameters'] ?? [], $documents['parameters'] ?? []);
    expect($documents)->not->toHaveKey('requestBody')
        ->and(array_column($documentParameters, 'name'))->toContain('kind')
        ->and($documents['responses'])->toHaveKeys([200, 401, 403, 404, 409]);

    $revoke = $spec['paths']['/api/v1/parcels/{parcel_uuid}/share']['delete'];
    expect($revoke['responses'])->toHaveKey(204)
        ->and($revoke['responses'][204])->not->toHaveKey('content');

    $cancel = $spec['paths']['/api/v1/parcels/{parcel_uuid}/cancel']['post'];
    expect($cancel['responses'][409]['content']['application/json']['schema']['example']['message'])
        ->toBe('Le colis ne peut pas être annulé dans son statut actuel.');

    $incident = $spec['paths']['/api/v1/parcels/{parcel_uuid}/incidents']['post'];
    $incidentSchema = $incident['requestBody']['content']['application/json']['schema'];
    expect($incidentSchema['properties']['kind']['enum'])
        ->toBe(['loss', 'damage', 'custody_discrepancy'])
        ->and($incidentSchema['properties']['description']['maxLength'])->toBe(2000)
        ->and($incident['responses'][409]['content']['application/json']['schema']['example']['message'])
        ->toBe('Ce colis n’a pas de référence logistique.')
        ->and($incident['responses'][422]['content']['application/json']['schema']['example']['message'])
        ->toBe('La valeur sélectionnée pour kind est invalide.');

    $routes = $spec['paths']['/api/v1/parcels/routes']['get'];
    $catalogue = parcelOpenApiExample($routes['responses'][200]['content']['application/json']);
    expect($catalogue['data'][0])->toHaveKeys(['origin', 'destination', 'international'])
        ->and($catalogue['meta'])->toHaveKeys(['goods_categories', 'out_of_gauge_items']);
    foreach (['/api/v1/parcels/quote', '/api/v1/parcels'] as $path) {
        $media = $spec['paths'][$path]['post']['requestBody']['content']['application/json'];
        $schema = $media['schema'];
        expect($schema['required'])->not->toContain('itinerary_departure_uuids')
            ->and($media['example']['deposit_hub_uuid'])->not->toBe($media['example']['destination_hub_uuid'])
            ->and($media['example'])->not->toHaveKey('itinerary_departure_uuids');
        expect($schema['properties'])->toHaveKeys(['declared_value', 'goods_category', 'is_out_of_gauge', 'out_of_gauge_items'])
            ->not->toHaveKey('corridor_uuid');
    }

    $store = $spec['paths']['/api/v1/parcels']['post'];
    $storeSchema = $store['requestBody']['content']['application/json']['schema'];
    expect($storeSchema['required'])->toContain('deposit_hub_uuid', 'destination_hub_uuid')
        ->and($storeSchema['properties'])->toHaveKeys(['deposit_hub_uuid', 'destination_hub_uuid']);

    foreach (['/api/v1/parcels/tracking/{reference}', '/api/v1/parcels/shared/{token}'] as $publicPath) {
        $operation = $spec['paths'][$publicPath]['get'];
        $parameters = array_merge(
            $spec['paths'][$publicPath]['parameters'] ?? [],
            $operation['parameters'] ?? [],
        );
        expect($parameters)->not->toBeEmpty()
            ->and($operation['security'])->toBe([]);
    }

    foreach (['/api/v1/parcels/tracking/{reference}', '/api/v1/parcels/shared/{token}', '/api/v1/parcels/routes'] as $publicPath) {
        $operation = $spec['paths'][$publicPath]['get'];
        expect($operation['security'])->toBe([]);
    }
});

it('matches every registered parcel operation and its authentication requirement', function (): void {
    $spec = Yaml::parseFile(base_path('../../docs/mintlify/api/openapi.yaml'));
    $paths = $spec['paths'];
    $published = [];
    foreach ($paths as $path => $item) {
        if (! preg_match('~^/api/v1/parcels(?:/|$)~', $path)) {
            continue;
        }
        foreach (array_intersect_key($item, array_flip(['get', 'post', 'put', 'patch', 'delete'])) as $method => $operation) {
            $published[strtoupper($method).' '.preg_replace('/\\{[^}]+\\}/', '{}', $path)] = ($operation['security'] ?? $spec['security'] ?? []) !== [];
        }
    }
    $registered = [];
    foreach (app('router')->getRoutes() as $route) {
        if ($route->named('api.v1.parcels.*')) {
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $registered[$method.' /'.preg_replace('/\\{[^}]+\\}/', '{}', $route->uri())] = in_array('auth:sanctum', $route->middleware(), true);
            }
        }
    }
    ksort($registered);
    ksort($published);
    expect($published)->toBe($registered);
});

it('documents private PDF downloads and typed JSON failures', function (string $kind): void {
    $paths = Yaml::parseFile(base_path('../../docs/mintlify/api/openapi.yaml'))['paths'];
    $responses = $paths['/api/v1/parcels/{parcel_uuid}/'.$kind.'.pdf']['get']['responses'];
    expect($responses[200]['content']['application/pdf']['schema']['format'])->toBe('binary')
        ->and($responses[200]['headers'] ?? [])->toHaveKeys(['Content-Disposition', 'Cache-Control']);
    foreach ([422 => 'unavailable', 500 => 'generation_failed'] as $status => $reason) {
        $example = parcelOpenApiExample($responses[$status]['content']['application/json']);
        expect($example['error']['code'])->toBe("parcel_{$kind}_{$reason}");
    }
})->with(['receipt', 'label']);

it('publishes the route constraint for each public tracking example', function (string $route, string $key): void {
    $paths = Yaml::parseFile(base_path('../../docs/mintlify/api/openapi.yaml'))['paths'];
    $parameter = $paths["/api/v1/parcels/$route/{{$key}}"]['parameters'][0];
    $constraint = app('router')->getRoutes()->getByName('api.v1.parcels.'.$route)->wheres[$key];
    expect($parameter['schema']['pattern'] ?? null)->toBe('^'.$constraint.'$')
        ->and($parameter['example'])->toMatch('/^'.$constraint.'$/');
})->with([['tracking', 'reference'], ['shared', 'token']]);

it('reuses a listed domestic route for the standard quote and intake examples', function (): void {
    $paths = Yaml::parseFile(base_path('../../docs/mintlify/api/openapi.yaml'))['paths'];
    $route = parcelOpenApiExample($paths['/api/v1/parcels/routes']['get']['responses'][200]['content']['application/json'])['data'][0];
    foreach (['/quote', ''] as $suffix) {
        $media = $paths['/api/v1/parcels'.$suffix]['post']['requestBody']['content']['application/json'];
        $body = $media['example'];
        expect($body['deposit_hub_uuid'])->toBe($route['origin']['uuid'])
            ->and($body['destination_hub_uuid'])->toBe($route['destination']['uuid'])
            ->and($body['weight_grams'])->toBe(5000)
            ->and($media['schema']['required'])->not->toContain('itinerary_departure_uuids')
            ->and($body)->toHaveKeys($media['schema']['required']);
        foreach (['itinerary_departure_uuids', 'goods_category', 'out_of_gauge_items', 'out_of_gauge_item'] as $optional) {
            expect($body)->not->toHaveKey($optional);
        }
    }

    foreach ([200, 201] as $status) {
        $response = parcelOpenApiExample($paths['/api/v1/parcels']['post']['responses'][$status]['content']['application/json'])['data'];
        expect($response['origin'])->toBe($route['origin']['city'])
            ->and($response['destination'])->toBe($route['destination']['city'])
            ->and($response['declared_grams'])->toBe(5000);
    }
});

it('documents public milestones and resumes a pending payment only from the private detail', function (): void {
    $spec = Yaml::parseFile(base_path('../../docs/mintlify/api/openapi.yaml'));
    foreach (['', '/{uuid}'] as $suffix) {
        $media = $spec['paths']['/api/v1/parcels'.$suffix]['get']['responses'][200]['content']['application/json'];
        $data = $media['schema']['properties']['data'];
        $fields = ($data['items'] ?? $data)['properties'];
        $example = $media['example']['data'];
        $parcel = $suffix === '' ? $example[0] : $example;
        expect($fields['timeline']['items']['properties'])->toHaveKeys(['kind', 'observed_at', 'city'])
            ->and($fields['last_seen_city']['nullable'])->toBeTrue()
            ->and($fields['active_payment']['nullable'])->toBeTrue()
            ->and($parcel)->toHaveKeys(['active_payment', 'timeline', 'last_seen_city']);
        if ($suffix === '') {
            expect($parcel['active_payment'])->toBeNull();
        } else {
            expect($parcel['active_payment']['status'])->toBe('pending')
                ->and($parcel['active_payment'])->toHaveKeys(['uuid', 'provider', 'method', 'amount', 'currency', 'created_at', 'expires_at']);
        }
    }
    foreach (['tracking/{reference}', 'shared/{token}'] as $path) {
        $public = $spec['paths']['/api/v1/parcels/'.$path]['get']['responses'][200];
        expect(json_encode($public, JSON_THROW_ON_ERROR))->not->toContain('active_payment');
    }
});

it('requires a usable terminal serial for the conductor manifest and scan', function (): void {
    $paths = Yaml::parseFile(base_path('../../docs/mintlify/api/openapi.yaml'))['paths'];
    foreach (['manifest' => 'get', 'scan' => 'post'] as $action => $method) {
        $operation = $paths['/api/v1/ops/parcels/departures/{departure_uuid}/'.$action][$method];
        $header = collect($operation['parameters'])->firstWhere('name', 'X-Terminal-Serial');
        expect($header['required'] ?? false)->toBeTrue()
            ->and($header['example'])->toBe('P501-CURL-01');
    }

    $body = $operation['requestBody']['content']['application/json'];
    expect($body['schema']['required'])->toEqualCanonicalizing(['operation_uuid', 'observed_at', 'reference', 'stop_uuid', 'direction'])
        ->and($body['example']['operation_uuid'])->not->toBe($body['example']['stop_uuid']);
});
