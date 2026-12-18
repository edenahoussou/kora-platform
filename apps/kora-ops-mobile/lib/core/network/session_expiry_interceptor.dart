import 'package:dio/dio.dart';

import '../constants/api_constants.dart';

/// Détecte un 401 sur **n'importe quel** appel API protégé et déclenche
/// [onSessionExpired] — c'est ce qui fait que "les appels API protégés
/// utilisent le mécanisme d'authentification validé" (périmètre du
/// ticket) ne dépend pas de chaque écran pour réagir à une session
/// expirée : un seul point, ici, couvre toute l'app.
///
/// Vérifie le code HTTP brut plutôt que le type [ApiException] déjà
/// traduit : l'ordre d'exécution des intercepteurs Dio sur une erreur est
/// l'inverse de leur ordre d'ajout, et cet intercepteur est ajouté
/// après ceux de `DioClient` — le statut HTTP, lui, est fiable quel que
/// soit cet ordre.
///
/// Exception : `session_not_opened`. Le jeton est valide, seule la session
/// OPS du terminal manque (handshake pas encore fait pour ce jeton). Ce
/// n'est pas une expiration : [onSessionNotOpened] rouvre la session au
/// lieu de déconnecter l'agent — sinon la connexion bouclait sur l'écran
/// PIN quand l'accueil appelait `ops/*` avant la fin du handshake.
/// Une fois la session rouverte, la requête refusée est rejouée une fois
/// sur [retryClient] : le middleware l'avait rejetée avant tout traitement,
/// la rejouer ne crée pas de doublon. L'agent ne voit pas l'incident.
class SessionExpiryInterceptor extends Interceptor {
  SessionExpiryInterceptor({
    required this.onSessionExpired,
    this.onSessionNotOpened,
    this.retryClient,
  });

  final void Function() onSessionExpired;

  /// Rouvre la session OPS ; `true` si elle l'est. `null` : traité comme
  /// une expiration (client sans session OPS).
  final Future<bool> Function()? onSessionNotOpened;

  /// Client qui rejoue la requête après réouverture (`null` : pas de
  /// rejeu, l'erreur remonte).
  final Dio? retryClient;

  /// Marque une requête déjà rejouée, pour ne jamais boucler.
  static const String retriedKey = 'kora_session_reopened';

  /// Code d'erreur OPS du corps (`{"error": {"code": …}}`), s'il y en a un.
  static String? opsErrorCode(Object? body) {
    if (body is Map) {
      final Object? error = body['error'];
      if (error is Map && error['code'] is String) {
        return error['code'] as String;
      }
    }
    return null;
  }

  @override
  Future<void> onError(
    DioException err,
    ErrorInterceptorHandler handler,
  ) async {
    // `logout` lui-même peut répondre 401 (token déjà invalide côté
    // serveur, c'est précisément pour ça qu'on l'appelle) : ne pas
    // redéclencher onSessionExpired dessus, sinon on retombe sur logout()
    // → 401 → onSessionExpired → logout() ... en boucle infinie. Filet de
    // sécurité en plus du fix côté AuthCubit.sessionExpired().
    final isLogoutCall = err.requestOptions.path == ApiConstants.logout;
    if (err.response?.statusCode == 401 && !isLogoutCall) {
      final Future<bool> Function()? reopen = onSessionNotOpened;
      if (reopen != null &&
          opsErrorCode(err.response?.data) == 'session_not_opened') {
        final RequestOptions options = err.requestOptions;
        final bool reopened = await reopen();
        final Dio? client = retryClient;
        if (reopened && client != null && options.extra[retriedKey] != true) {
          options.extra[retriedKey] = true;
          try {
            handler.resolve(await client.fetch<dynamic>(options));
          } on DioException catch (retryError) {
            handler.next(retryError);
          }
          return;
        }
      } else {
        onSessionExpired();
      }
    }
    handler.next(err);
  }
}
