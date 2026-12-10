import '../../../../core/result/result.dart';
import '../../../vente_bord/domain/entities/onboard_seat.dart';
import '../entities/guichet_catalog.dart';
import '../entities/guichet_sale_outcome.dart';
import '../entities/guichet_traveller.dart';

/// Couche DOMAIN — vente guichet : composer et vendre n'importe quel
/// trajet, comme un agent au comptoir KORA.
///
/// Comme pour la vente à bord, **le serveur tranche tout** : les villes
/// desservies, les départs d'un jour, les places encore libres, le prix,
/// la réservation et l'encaissement. Le terminal compose la recherche,
/// affiche ce qu'on lui répond, et n'invente jamais un départ ni un prix.
///
/// Les entités de « fin de parcours » (siège, voyageur, tarif,
/// encaissement, billet) sont **partagées avec la vente à bord**
/// (`features/vente_bord/domain`) : vendre un siège est le même geste,
/// qu'on monte en route ou qu'on achète au comptoir. Seul l'amont diffère
/// — ici on cherche un trajet au lieu de partir d'un départ déjà affecté.
abstract class GuichetSaleRepository {
  /// Les villes desservies, pour composer un trajet.
  Future<Result<List<GuichetCity>>> cities();

  /// Les départs qui desservent le trajet cherché, ce jour-là.
  ///
  /// Une liste vide est un résultat, pas une erreur : aucun départ ne
  /// relie ces deux villes à cette date.
  Future<Result<List<GuichetDeparture>>> searchDepartures(
    GuichetSearchCriteria criteria,
  );

  /// Le plan de salle du départ choisi : les sièges encore vendables sur
  /// le tronçon [GuichetDeparture.originStopUuid] →
  /// [GuichetDeparture.destinationStopUuid].
  Future<Result<List<OnboardSeat>>> seats(GuichetDeparture departure);

  /// Conclut l'opération : **réserver** (tenue de place sans encaissement)
  /// ou **vendre** (encaissement immédiat), selon [kind]. Le serveur émet
  /// la référence, fige le montant et renvoie l'état payé / à payer.
  ///
  /// [travellers] porte l'identité saisie par siège ; une liaison
  /// internationale exige la pièce d'identité (côté formulaire).
  Future<Result<GuichetSaleOutcome>> settle({
    required GuichetDeparture departure,
    required List<GuichetTraveller> travellers,
    required GuichetSaleKind kind,
  });
}
