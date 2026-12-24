import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/features/parcels/data/models/parcel_dtos.dart';
import 'package:kora_ops_mobile/features/parcels/domain/entities/parcel_manifest.dart';
import 'package:kora_ops_mobile/features/parcels/domain/entities/parcel_scan_status.dart';

/// Réponse `GET /ops/parcels/departures/{uuid}/manifest` du contrat MEZ-234.
Map<String, dynamic> _manifestBody() => <String, dynamic>{
  'data': <String, dynamic>{
    'departure': <String, dynamic>{
      'uuid': 'ab68ffbd-8eba-4e1c-97fd-e28169199899',
      'line_code': 'COT-PKO',
      'line_name': 'Cotonou - Parakou',
      'bus_registration': 'BT-1234-RB',
      'departure_date': '2026-12-22',
      'departure_time': '12:00',
      'status': 'boarding',
      'origin_stop': 'Cotonou',
      'destination_stop': 'Parakou',
    },
    'stops': <Map<String, dynamic>>[
      <String, dynamic>{
        'sequence': 1,
        'uuid': '1f5abe52-12db-4f6c-9fff-53b57af809e6',
        'name': 'Cotonou',
        'city': 'Cotonou',
      },
      <String, dynamic>{
        'sequence': 2,
        'uuid': '375ffeaf-d760-47dc-9947-7ad6363397bb',
        'name': 'Parakou',
        'city': 'Parakou',
      },
    ],
    'summary': <String, dynamic>{
      'parcels': 1,
      'weight_grams': 3000,
      'loaded': 0,
      'unloaded': 0,
    },
    'parcels': <Map<String, dynamic>>[
      <String, dynamic>{
        'sequence': 1,
        'reference': 'KC-20261222-38616',
        'weight_grams': 3000,
        'status': 'assigned',
        'origin_stop_uuid': '1f5abe52-12db-4f6c-9fff-53b57af809e6',
        'origin_stop': 'Cotonou',
        'destination_stop_uuid': '375ffeaf-d760-47dc-9947-7ad6363397bb',
        'destination_stop': 'Parakou',
        'load_stop_uuid': '1f5abe52-12db-4f6c-9fff-53b57af809e6',
        'load_stop': 'Cotonou',
        'unload_stop_uuid': '375ffeaf-d760-47dc-9947-7ad6363397bb',
        'unload_stop': 'Parakou',
        'loaded_at': null,
        'unloaded_at': null,
        'qr_payload':
            'https://staging.koraexpress.app/api/v1/parcels/tracking/KC-20261222-38616',
      },
    ],
    'version': 'ea60e28b',
    'generated_at': '2026-12-22T09:00:00+00:00',
  },
};

/// Premier colis du corps, sans accès dynamique (lint `avoid_dynamic_calls`).
Map<String, dynamic> _firstParcel(Map<String, dynamic> body) {
  final Map<String, dynamic> data = body['data'] as Map<String, dynamic>;
  final List<dynamic> parcels = data['parcels'] as List<dynamic>;
  return parcels.first as Map<String, dynamic>;
}

void main() {
  group('ParcelDtos.manifest', () {
    test('lit l\'en-tête, les arrêts, les compteurs et les colis', () {
      final ParcelManifest manifest = ParcelDtos.manifest(_manifestBody());

      expect(manifest.departure.uuid, 'ab68ffbd-8eba-4e1c-97fd-e28169199899');
      expect(manifest.departure.lineCode, 'COT-PKO');
      expect(manifest.departure.busRegistration, 'BT-1234-RB');
      expect(manifest.stops, hasLength(2));
      expect(manifest.stops.last.name, 'Parakou');
      expect(manifest.summary.parcels, 1);
      expect(manifest.summary.weightGrams, 3000);
      expect(manifest.version, 'ea60e28b');
      expect(manifest.generatedAt, isNotNull);
    });

    test('un colis sans loaded_at/unloaded_at est « à charger »', () {
      final ParcelManifest manifest = ParcelDtos.manifest(_manifestBody());
      final ManifestParcel parcel = manifest.parcels.single;

      expect(parcel.reference, 'KC-20261222-38616');
      expect(parcel.loadStop, 'Cotonou');
      expect(parcel.unloadStop, 'Parakou');
      expect(parcel.loadState, ParcelLoadState.toLoad);
      expect(parcel.qrPayload, contains('tracking/KC-20261222-38616'));
    });

    test('loaded_at renseigné et unloaded_at nul → « en soute »', () {
      final Map<String, dynamic> body = _manifestBody();
      _firstParcel(body)['loaded_at'] = '2026-12-22T09:00:00Z';

      final ManifestParcel parcel = ParcelDtos.manifest(body).parcels.single;
      expect(parcel.loadState, ParcelLoadState.inHold);
    });

    test('unloaded_at renseigné → « déchargé »', () {
      final Map<String, dynamic> body = _manifestBody();
      final Map<String, dynamic> parcel = _firstParcel(body);
      parcel['loaded_at'] = '2026-12-22T09:00:00Z';
      parcel['unloaded_at'] = '2026-12-22T14:00:00Z';

      expect(
        ParcelDtos.manifest(body).parcels.single.loadState,
        ParcelLoadState.unloaded,
      );
    });

    test('corps vide ou inattendu ne lève pas', () {
      expect(ParcelDtos.manifest(null).parcels, isEmpty);
      expect(ParcelDtos.manifest(<String, dynamic>{}).stops, isEmpty);
    });
  });

  group('ParcelDtos.scan', () {
    test('lit la référence et le statut d\'un scan accepté', () {
      final Map<String, dynamic> body = <String, dynamic>{
        'data': <String, dynamic>{
          'reference': 'KC-20261222-38616',
          'status': 'loaded',
        },
      };

      expect(ParcelDtos.scanReference(body), 'KC-20261222-38616');
      expect(ParcelDtos.scanStatus(body), ParcelScanStatus.loaded);
    });

    test('status in_transit et return_arrived', () {
      expect(
        ParcelDtos.scanStatus(<String, dynamic>{
          'data': <String, dynamic>{'status': 'in_transit'},
        }),
        ParcelScanStatus.inTransit,
      );
      expect(
        ParcelDtos.scanStatus(<String, dynamic>{
          'data': <String, dynamic>{'status': 'return_arrived'},
        }),
        ParcelScanStatus.returnArrived,
      );
    });

    test('lit code et message d\'un refus métier', () {
      final Map<String, dynamic> body = <String, dynamic>{
        'message': 'Ce colis est déjà chargé sur ce départ.',
        'error': <String, dynamic>{
          'code': 'parcel_already_loaded',
          'message': 'Ce colis est déjà chargé sur ce départ.',
        },
      };

      expect(ParcelDtos.errorCode(body), 'parcel_already_loaded');
      expect(
        ParcelDtos.errorMessage(body),
        'Ce colis est déjà chargé sur ce départ.',
      );
    });

    test('errorMessage retombe sur le message de premier niveau', () {
      expect(
        ParcelDtos.errorMessage(<String, dynamic>{
          'message': 'Donnée invalide.',
        }),
        'Donnée invalide.',
      );
      expect(ParcelDtos.errorCode(<String, dynamic>{'message': 'x'}), isNull);
    });
  });
}
