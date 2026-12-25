import 'package:flutter/foundation.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:geolocator/geolocator.dart';
import 'package:kora_ops_mobile/features/tracking/data/services/geolocator_location_provider.dart';
import 'package:kora_ops_mobile/features/tracking/domain/entities/tracking_position_source.dart';
import 'package:kora_ops_mobile/features/tracking/domain/services/location_fix.dart';

void main() {
  LocationSettings settingsFor(TargetPlatform platform) =>
      GeolocatorLocationProvider.settingsFor(
        platform,
        intervalSeconds: 12,
        minDistanceMeters: 15,
      );

  test('iOS garde le suivi actif écran verrouillé', () {
    final LocationSettings settings = settingsFor(TargetPlatform.iOS);

    expect(settings, isA<AppleSettings>());
    final AppleSettings apple = settings as AppleSettings;
    expect(apple.allowBackgroundLocationUpdates, isTrue);
    expect(apple.showBackgroundLocationIndicator, isTrue);
    expect(apple.pauseLocationUpdatesAutomatically, isFalse);
    expect(apple.distanceFilter, 15);
  });

  test('iOS ne garde qu\'un point par intervalle', () async {
    final DateTime start = DateTime(2026, 12, 25, 8);
    final Stream<LocationFix> everySecond =
        Stream<LocationFix>.fromIterable(<LocationFix>[
          for (int second = 0; second <= 36; second++)
            LocationFix(
              latitude: 6.37,
              longitude: 2.39,
              accuracyMeters: 5,
              timestamp: start.add(Duration(seconds: second)),
              source: TrackingPositionSource.gps,
            ),
        ]);

    final List<LocationFix> kept = await GeolocatorLocationProvider.atMostEvery(
      everySecond,
      const Duration(seconds: 12),
    ).toList();

    expect(
      kept.map((LocationFix fix) => fix.timestamp.difference(start).inSeconds),
      <int>[0, 12, 24, 36],
    );
  });

  test('Android garde son intervalle de mesure', () {
    final LocationSettings settings = settingsFor(TargetPlatform.android);

    expect(settings, isA<AndroidSettings>());
    expect(
      (settings as AndroidSettings).intervalDuration,
      const Duration(seconds: 12),
    );
  });
}
