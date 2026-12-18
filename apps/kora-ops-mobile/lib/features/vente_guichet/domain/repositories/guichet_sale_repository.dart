import 'dart:typed_data';

import '../../../../core/result/result.dart';
import '../entities/guichet_catalog.dart';
import '../entities/guichet_payment.dart';
import '../entities/guichet_sale_outcome.dart';
import '../entities/guichet_traveller.dart';
import '../entities/sale_seat.dart';

/// Couche DOMAIN — vente guichet : composer et vendre n'importe quel
/// trajet, comme un agent au comptoir KORA.
///
/// **Le serveur tranche tout** : les villes
/// desservies, les départs d'un jour, les places encore libres, le prix,
/// la réservation et l'encaissement. Le terminal compose la recherche,
/// affiche ce qu'on lui répond, et n'invente jamais un départ ni un prix.
///
/// En attendant des routes guichet propres au convoyeur, l'implémentation
/// réelle s'appuie sur l'API de l'app passager (`bus/*`, `bookings/*`,
/// `payments/*`) : pas d'espèces, et le serveur classe ces ventes au
/// canal de l'app.
abstract class GuichetSaleRepository {
  /// Les villes desservies, pour composer un trajet.
  Future<Result<List<GuichetCity>>> cities();

  /// Les départs directs qui desservent le trajet cherché, ce jour-là,
  /// pour [passengers] voyageurs — et ceux du retour sur un aller-retour.
  ///
  /// Une liste vide est un résultat, pas une erreur : aucun départ ne
  /// relie ces deux villes à cette date.
  Future<Result<GuichetDepartureSearch>> searchDepartures(
    GuichetSearchCriteria criteria, {
    int passengers = 1,
  });

  /// Le plan de salle du départ choisi : les sièges encore vendables sur
  /// le tronçon [GuichetDeparture.originStopUuid] →
  /// [GuichetDeparture.destinationStopUuid].
  Future<Result<List<SaleSeat>>> seats(GuichetDeparture departure);

  /// Fige le prix, retient les places et enregistre les voyageurs.
  ///
  /// Sur un aller-retour, [returnDeparture] et [returnSeatCodes] (un siège
  /// par voyageur, dans le même ordre que [travellers]) entrent dans la
  /// **même** réservation : un seul devis, un seul paiement.
  ///
  /// [idempotencyKey] protège d'un doublon : la même clé rejouée (double
  /// appui, réseau coupé au mauvais moment) rend la même réservation.
  Future<Result<GuichetBooking>> book({
    required GuichetDeparture departure,
    required List<GuichetTraveller> travellers,
    required String idempotencyKey,
    GuichetDeparture? returnDeparture,
    List<String> returnSeatCodes = const <String>[],
  });

  /// Les moyens d'encaissement que le serveur accepte pour le guichet.
  Future<Result<List<GuichetPaymentOption>>> paymentOptions();

  /// Lance l'encaissement : le payeur reçoit la demande sur son téléphone.
  ///
  /// Sous la même [idempotencyKey], une seconde demande rend le paiement
  /// déjà ouvert au lieu d'en créer un autre.
  Future<Result<GuichetPayment>> pay({
    required String reservationUuid,
    required GuichetPaymentOption option,
    required String phone,
    required String idempotencyKey,
    String? network,
  });

  /// Encaisse au comptoir (espèces ou Mobile Money sur un compte de
  /// l'agence) dans la caisse ouverte du convoyeur — contrat proposé, voir
  /// `docs/api/plan-api-caisse-guichet-convoyeur.md`. Le paiement revient
  /// confirmé : le convoyeur a l'argent en main ou a vu la transaction.
  ///
  /// Sous la même [idempotencyKey], un second envoi rend le même paiement.
  Future<Result<GuichetPayment>> payAtCounter({
    required String reservationUuid,
    required int amount,
    required CounterPayment payment,
    required String idempotencyKey,
  });

  /// Demande au serveur où en est le paiement (il interroge le
  /// prestataire).
  Future<Result<GuichetPayment>> verifyPayment(String paymentUuid);

  /// Les billets émis pour la réservation, un par voyageur. Une liste
  /// vide signifie que l'émission n'est pas encore terminée.
  Future<Result<List<GuichetTicket>>> tickets(String reservationUuid);

  /// Statut d'une réservation tel que le serveur l'écrit (`held`, `paid`,
  /// `ticketed`, `cancelled`, `expired`…) ; `null` s'il ne la connaît pas.
  /// Sert à « Mes ventes » pour suivre une vente après coup.
  Future<Result<String?>> reservationStatus(String reservationUuid);

  /// Le PDF d'un billet émis, pour le partager, l'enregistrer ou
  /// l'imprimer.
  Future<Result<Uint8List>> ticketPdf(String ticketUuid);
}
