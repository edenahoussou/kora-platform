import '../../../../core/result/result.dart';
import '../entities/onboard_fare.dart';
import '../entities/onboard_sale.dart';
import '../entities/onboard_seat.dart';
import '../entities/onboard_segment.dart';

/// Couche DOMAIN : vendre un billet à bord, pendant le trajet.
///
/// Toutes les décisions appartiennent au serveur — ce que le convoyeur a
/// le droit de vendre, à quel prix, et si l'argent est arrivé. Le
/// terminal ne tranche rien : il demande, il affiche, il imprime.
///
/// **Pas de file hors ligne**, contrairement à `BoardingRepository` ou
/// `IncidentRepository`. Vendre exige un prix figé, un siège retenu et un
/// encaissement confirmé : trois choses qu'un terminal isolé ne peut pas
/// décider sans risquer de vendre deux fois le même siège. Hors
/// connexion, la vente est refusée — pas mise en attente.
abstract class OnboardSaleRepository {
  /// Ce que le serveur autorise à vendre sur ce départ, maintenant.
  ///
  /// Première chose demandée à l'ouverture de l'écran : c'est elle qui
  /// dit si la vente est seulement possible, et entre quels arrêts.
  Future<Result<OnboardSaleWindow>> saleWindow(String departureUuid);

  /// Les sièges vendables entre deux arrêts.
  ///
  /// La disponibilité se calcule **par segment** : un siège occupé de
  /// Cotonou à Bohicon est libre de Bohicon à Parakou.
  Future<Result<List<OnboardSeat>>> seats({
    required String departureUuid,
    required String originStopUuid,
    required String destinationStopUuid,
  });

  /// Fige le prix du segment.
  ///
  /// À demander juste avant [hold] : un devis expire vite, et le serveur
  /// refuse de retenir un siège sur un devis périmé.
  Future<Result<OnboardFare>> quote({
    required String departureUuid,
    required String originStopUuid,
    required String destinationStopUuid,
    int passengers = 1,
  });

  /// Retient le siège au nom du voyageur.
  ///
  /// [idempotencyKey] est **obligatoire** côté serveur
  /// (`CreateItineraryHoldAction`) : rejouer la même clé rend la
  /// réservation déjà créée au lieu d'en ouvrir une seconde. C'est ce qui
  /// protège d'un double billet quand le réseau coupe au mauvais moment.
  /// Un billet par voyageur : [travellers] porte autant d'entrées que de
  /// places vendues, chacune rattachée à son siège ([OnboardTraveller.seatCode]).
  Future<Result<OnboardHold>> hold({
    required String departureUuid,
    required OnboardFare fare,
    required String originStopUuid,
    required String destinationStopUuid,
    required List<OnboardTraveller> travellers,
    required String idempotencyKey,
  });

  /// Les modes d'encaissement que le serveur accepte pour cette vente.
  ///
  /// Lu, jamais codé en dur : le mode retenu pour la vente à bord est une
  /// décision serveur, et cet écran suit ce qu'on lui annonce.
  Future<Result<List<OnboardPaymentOption>>> paymentOptions(
    String departureUuid,
  );

  /// Demande l'encaissement.
  ///
  /// Rend l'état **du serveur**. Une réponse `pending` n'est pas un
  /// succès : il faut continuer à demander avec [settlementStatus]
  /// jusqu'à ce que le serveur confirme, échoue, ou que le convoyeur
  /// abandonne.
  ///
  /// Même [idempotencyKey] que [hold] : une seconde tentative après une
  /// coupure ne doit compter la recette qu'une fois.
  Future<Result<OnboardSettlement>> settle({
    required String departureUuid,
    required String reservationUuid,
    required OnboardPaymentOption option,
    required String idempotencyKey,
    int? amountReceived,
    String? payerPhone,
    String? mobileMoneyNetwork,
    String? providerReference,
  });

  /// Où en est l'encaissement, selon le serveur.
  Future<Result<OnboardSettlement>> settlementStatus({
    required String departureUuid,
    required String paymentUuid,
  });

  /// Le billet émis, une fois l'encaissement confirmé.
  ///
  /// Une liste vide est un résultat, pas une erreur : l'émission suit la
  /// confirmation, et l'écran peut arriver avant que le serveur ait fini.
  ///
  /// Le départ fait partie de l'adresse : le billet se lit sur le départ
  /// qui le porte, pas sur la seule réservation — c'est ce qui permet au
  /// serveur d'appliquer les mêmes gardes qu'au reste du parcours.
  Future<Result<List<OnboardTicket>>> tickets({
    required String departureUuid,
    required String reservationUuid,
  });
}
