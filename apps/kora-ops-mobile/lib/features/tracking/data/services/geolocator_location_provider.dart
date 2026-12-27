import 'package:flutter/foundation.dart';
import 'package:geolocator/geolocator.dart';

import '../../domain/entities/tracking_position_source.dart';
import '../../domain/services/location_fix.dart';
import '../../domain/services/location_permission_status.dart';
import '../../domain/services/location_provider.dart';

/// Implémentation réelle — GPS de l'OS (`FusedLocationProviderClient` sur
/// Android), identique que le terminal soit un P501 ou un téléphone (voir
/// docstring `LocationProvider`). On ne demande que la permission « pendant
/// l'utilisation » (`ACCESS_FINE/COARSE_LOCATION`) : le suivi tourne ensuite
/// dans un service premier plan `location`, sans `ACCESS_BACKGROUND_LOCATION`
/// (retiré pour la publication Play Store, voir AndroidManifest). On ne
/// sollicite donc jamais « Toujours autoriser ».
class GeolocatorLocationProvider implements LocationProvider {
  /// En dessous de ce seuil de précision (mètres), la mesure est
  /// considérée comme un fix GPS direct plutôt qu'une position dégradée
  /// issue du réseau/Wi-Fi (`FusedLocationProviderClient` ne distingue
  /// pas la source elle-même via l'API cross-platform de geolocator —
  /// heuristique documentée plutôt qu'une vraie lecture de source, voir
  /// `docs/tracking-location-source.md` côté backend).
  static const double _gpsAccuracyThresholdMeters = 20;

  @override
  Future<LocationPermissionStatus> checkPermission() async {
    return _statusOf(await Geolocator.checkPermission());
  }

  @override
  Future<LocationPermissionStatus> requestPermission() async {
    LocationPermission permission = await Geolocator.checkPermission();
    if (permission == LocationPermission.denied) {
      permission = await Geolocator.requestPermission();
    }
    return _statusOf(permission);
  }

  /// On ne distingue plus l'arrière-plan : « pendant l'utilisation »
  /// (`whileInUse`) suffit au suivi (service premier plan). On ne demande
  /// donc jamais `locationAlways`, et [checkPermission] reste une simple
  /// lecture sans boîte de dialogue système.
  LocationPermissionStatus _statusOf(LocationPermission permission) {
    switch (permission) {
      case LocationPermission.denied:
      case LocationPermission.unableToDetermine:
        return LocationPermissionStatus.denied;
      case LocationPermission.deniedForever:
        return LocationPermissionStatus.deniedForever;
      case LocationPermission.always:
        return LocationPermissionStatus.grantedAlways;
      case LocationPermission.whileInUse:
        return LocationPermissionStatus.grantedWhileInUse;
    }
  }

  @override
  Future<bool> isLocationServiceEnabled() =>
      Geolocator.isLocationServiceEnabled();

  @override
  Future<bool> hasPreciseAccuracy() async {
    try {
      final LocationAccuracyStatus status =
          await Geolocator.getLocationAccuracy();
      return status == LocationAccuracyStatus.precise;
    } on Object {
      // Plateforme/version qui ne distingue pas précise/approximative
      // (avant Android 12) — pas une restriction dans ce cas.
      return true;
    }
  }

  @override
  Stream<LocationFix> watchPosition({
    required int intervalSeconds,
    required double minDistanceMeters,
  }) {
    final LocationSettings settings = settingsFor(
      defaultTargetPlatform,
      intervalSeconds: intervalSeconds,
      minDistanceMeters: minDistanceMeters,
    );

    final Stream<LocationFix> fixes = Geolocator.getPositionStream(
      locationSettings: settings,
    ).map(_fixOf);
    return defaultTargetPlatform == TargetPlatform.iOS
        ? atMostEvery(fixes, Duration(seconds: intervalSeconds))
        : fixes;
  }

  /// iOS n'a pas de service premier plan : c'est `allowBackgroundLocation
  /// Updates` (avec le mode `location` d'Info.plist) qui garde le suivi
  /// actif écran verrouillé, toujours avec la seule permission « pendant
  /// l'utilisation ». iOS ne connaît pas d'intervalle, seulement la distance :
  /// voir [atMostEvery].
  @visibleForTesting
  static LocationSettings settingsFor(
    TargetPlatform platform, {
    required int intervalSeconds,
    required double minDistanceMeters,
  }) {
    if (platform == TargetPlatform.iOS) {
      return AppleSettings(
        accuracy: LocationAccuracy.high,
        distanceFilter: minDistanceMeters.round(),
        activityType: ActivityType.automotiveNavigation,
        allowBackgroundLocationUpdates: true,
        showBackgroundLocationIndicator: true,
      );
    }
    return AndroidSettings(
      accuracy: LocationAccuracy.high,
      distanceFilter: minDistanceMeters.round(),
      intervalDuration: Duration(seconds: intervalSeconds),
      // Pas de forceLocationManager : FusedLocationProviderClient reste
      // le comportement par défaut recommandé.
    );
  }

  /// Un bus en marche franchit la distance minimale chaque seconde : sans
  /// ce filtre, iOS enverrait douze fois plus de points qu'Android.
  @visibleForTesting
  static Stream<LocationFix> atMostEvery(
    Stream<LocationFix> fixes,
    Duration interval,
  ) {
    DateTime? last;
    return fixes.where((LocationFix fix) {
      final DateTime? previous = last;
      if (previous != null && fix.timestamp.difference(previous) < interval) {
        return false;
      }
      last = fix.timestamp;
      return true;
    });
  }

  @override
  Stream<bool> watchServiceEnabled() => Geolocator.getServiceStatusStream().map(
    (ServiceStatus status) => status == ServiceStatus.enabled,
  );

  LocationFix _fixOf(Position position) {
    final double accuracy = position.accuracy;

    return LocationFix(
      latitude: position.latitude,
      longitude: position.longitude,
      accuracyMeters: accuracy,
      timestamp: position.timestamp,
      source: accuracy <= _gpsAccuracyThresholdMeters
          ? TrackingPositionSource.gps
          : TrackingPositionSource.fused,
      speedKmh: position.speed >= 0 ? position.speed * 3.6 : null,
      headingDegrees: _normalizedHeading(position.heading),
    );
  }

  /// Le backend exige `heading_degrees` dans [0, 359.99] (voir
  /// `IngestTrackingPositionsRequest` côté backend) — mais certains
  /// appareils/API GPS renvoient 360.0 pour le nord (convention boussole
  /// équivalente à 0°), qui dépassait cette borne et faisait rejeter
  /// TOUT le lot contenant cette position, indéfiniment (échange du
  /// 24/09/2026 : HTTP 422 en boucle, aucune position du lot n'était
  /// jamais marquée synchronisée — voir `TrackingSyncEngine.flush`,
  /// aucun découpage par position individuelle en cas d'échec).
  double? _normalizedHeading(double heading) {
    if (heading < 0) {
      return null; // -1 : direction inconnue (convention Geolocator/GPS).
    }
    final double normalized = heading % 360;
    // `% 360` sur 360.0 pile donne déjà 0.0, mais une valeur comme
    // 359.999999 (imprécision flottante) resterait au-dessus de 359.99 —
    // ramenée à 0 par sécurité, plutôt que de faire à nouveau échouer le
    // lot pour un centième de degré.
    return normalized > 359.99 ? 0 : normalized;
  }
}
