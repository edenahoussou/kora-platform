import '../../../../core/result/result.dart';
import '../entities/cash_session.dart';

/// Couche DOMAIN — la caisse du convoyeur au guichet.
///
/// Même règle qu'au guichet web : on n'encaisse rien sans caisse ouverte
/// du jour. Le serveur tient les soldes ; le terminal ne fait que les
/// afficher et transmettre les montants comptés avec leurs photos.
///
/// Le contrat d'API proposé est décrit dans
/// `docs/api/plan-api-caisse-guichet-convoyeur.md`.
abstract class CaisseRepository {
  /// La session en cours de l'agent, s'il en a une, et de quoi en ouvrir.
  Future<Result<CashOverview>> overview();

  /// Ouvre la caisse : un fond compté et photographié par compte.
  Future<Result<CashSession>> open({
    required List<CashOpeningLine> lines,
    String? registerUuid,
  });

  /// Ferme la caisse : le montant compté et photographié par compte. La
  /// session passe en attente de validation par l'agence.
  Future<Result<CashSession>> close({
    required String sessionUuid,
    required List<CashClosingLine> lines,
  });
}
