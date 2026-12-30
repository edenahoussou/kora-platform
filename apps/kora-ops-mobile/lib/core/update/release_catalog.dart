import 'package:dio/dio.dart';

import 'app_version.dart';

/// Ce qu'une boutique dit de la dernière version publiée.
class StoreRelease {
  const StoreRelease({
    required this.version,
    required this.storeUrl,
    this.mandatory = false,
  });

  /// La version en ligne sur la boutique, telle qu'elle l'annonce.
  final AppVersion version;

  /// La fiche de l'application, à ouvrir pour mettre à jour.
  final String storeUrl;

  /// Vrai quand le serveur impose cette version.
  ///
  /// Une boutique annonce ce qui est publié, jamais ce qu'il faut
  /// absolument installer. Tant qu'aucun serveur KORA ne tranche pour
  /// l'app convoyeur, une mise à jour se propose et ne s'impose pas.
  final bool mandatory;
}

/// Qui sait ce qui est publié.
///
/// Isolé derrière cette interface pour deux raisons : la réponse vient
/// d'un service qui n'est pas le nôtre, et la décision — proposer ou se
/// taire — doit se tester sans boutique ni réseau.
abstract class ReleaseCatalog {
  /// La dernière version publiée, ou `null` quand on ne peut pas savoir.
  ///
  /// **Nul n'est pas une erreur** : application absente de la boutique,
  /// réseau coupé, réponse inattendue. Dans tous ces cas l'app se tait et
  /// laisse passer — un contrôle de version ne doit jamais s'interposer
  /// entre l'agent et son travail.
  Future<StoreRelease?> latest(AppVersion installed);
}

/// Lit l'App Store, sans serveur KORA ni authentification.
///
/// Apple publie une fiche de recherche ouverte : en lui donnant
/// l'identifiant du bundle, elle rend la version **réellement en ligne**
/// et l'adresse de la fiche. C'est la boutique elle-même qui répond, donc
/// la réponse ne peut pas se désynchroniser de ce que l'agent trouvera en
/// touchant « Mettre à jour ».
///
/// Un endpoint KORA resterait utile pour une chose que la boutique ne
/// sait pas dire — imposer une version minimale en cas de panne — et
/// viendrait alors s'ajouter ici, derrière la même interface.
class AppStoreReleaseCatalog implements ReleaseCatalog {
  AppStoreReleaseCatalog({
    required this.bundleId,
    required this.country,
    Dio? client,
  }) : _dio =
           client ??
           // Un client **neuf**, et non celui de l'app : le nôtre porte
           // l'adresse de l'API KORA et le jeton de session dans ses
           // intercepteurs. Rien de tout cela n'a à partir chez Apple.
           Dio(
             BaseOptions(
               connectTimeout: const Duration(seconds: 5),
               receiveTimeout: const Duration(seconds: 5),
             ),
           );

  final Dio _dio;

  /// `com.koraexpress.opsmobile`, l'identifiant de la fiche iOS.
  final String bundleId;

  /// La boutique interrogée (`bj`). Une fiche peut être publiée dans
  /// certains pays seulement, et la recherche sans pays répond alors
  /// qu'elle n'existe pas.
  final String country;

  static const String _endpoint = 'https://itunes.apple.com/lookup';

  @override
  Future<StoreRelease?> latest(AppVersion installed) async {
    try {
      final response = await _dio.get<dynamic>(
        _endpoint,
        queryParameters: {'bundleId': bundleId, 'country': country},
      );

      return _releaseOf(response.data);
    } on Exception {
      // Réseau coupé, Apple indisponible, réponse illisible : il n'y a
      // rien à annoncer, et rien à dire à l'agent.
      return null;
    }
  }

  /// Lit la fiche, ou rend `null` si elle ne dit pas ce qu'on attend.
  static StoreRelease? _releaseOf(Object? data) {
    if (data is! Map) return null;

    final results = data['results'];
    if (results is! List || results.isEmpty) return null;

    final first = results.first;
    if (first is! Map) return null;

    final version = AppVersion.tryParse(first['version']?.toString());
    final url = first['trackViewUrl']?.toString();
    if (version == null || url == null || url.isEmpty) return null;

    return StoreRelease(version: version, storeUrl: url);
  }
}

/// Le catalogue de là où il n'y a rien à lire.
///
/// Sur Android, Google Play fait le travail lui-même et bien mieux : il
/// connaît l'appareil, la version installée, les restrictions du compte.
/// Lui superposer une comparaison maison afficherait deux propositions
/// pour une seule mise à jour.
class SilentReleaseCatalog implements ReleaseCatalog {
  const SilentReleaseCatalog();

  @override
  Future<StoreRelease?> latest(AppVersion installed) async => null;
}
