import 'package:equatable/equatable.dart';

import 'colis_quote.dart';

/// Couche DOMAIN : le colis tel que le serveur le tient.
///
/// L'app n'invente ni son état, ni sa référence, ni son prix : elle les
/// lit. Un dossier pré-enregistré n'a d'ailleurs **pas encore de
/// référence** — elle naît au paiement, et c'est le serveur qui la
/// donne.
class ColisParcel extends Equatable {
  const ColisParcel({
    required this.uuid,
    required this.status,
    required this.weightGrams,
    required this.declaredGrams,
    required this.inspectionState,
    this.origin,
    this.destination,
    this.senderName,
    this.recipientName,
    this.reference,
    this.trackingUrl,
    this.quote,
    this.expiresAt,
  });

  final String uuid;

  /// `KC-20261130-00042`, ou `null` tant que rien n'est payé.
  final String? reference;

  final String? trackingUrl;

  /// `registered`, `weighed`, `ready`, `assigned`, `arrived`,
  /// `available`, `withdrawn`… tel que le serveur le nomme. L'app ne
  /// traduit cet état qu'à l'affichage.
  final String status;

  /// Le poids retenu, et celui qui avait été déclaré : tant que le
  /// guichet n'a pas pesé, les deux sont égaux.
  final int weightGrams;
  final int declaredGrams;

  /// `pending_inspection`, `accepted` ou `refused`.
  final String inspectionState;

  /// Les villes du corridor, telles que le serveur les nomme.
  final String? origin;
  final String? destination;

  /// Qui envoie et qui retire.
  ///
  /// Le contrat ne dit **pas** lequel des deux est le titulaire du
  /// compte : `GET parcels` rend aussi bien les envois que les colis
  /// qu'on attend, sans les distinguer. Comparer le nom de
  /// l'expéditeur à celui du compte est le seul moyen dont l'app
  /// dispose aujourd'hui, et c'est un pis-aller.
  final String? senderName;
  final String? recipientName;

  /// Le montant dû, dès que le serveur l'a arrêté.
  final ColisQuote? quote;

  /// La date au-delà de laquelle le pré-enregistrement tombe.
  final DateTime? expiresAt;

  /// Le dossier attend encore le dépôt physique.
  bool get isPreregistered => status == preregistered;

  /// Le guichet a pesé : c'est l'état du serveur qui le dit, et lui
  /// seul. Comparer le poids constaté au poids déclaré ne le dirait
  /// pas — une balance qui confirme l'estimation au gramme près n'a
  /// pas moins pesé.
  bool get isWeighed => status == weighed;

  /// La balance a-t-elle démenti l'estimation ? C'est l'écart qui
  /// explique un reclassement tarifaire, pas la pesée elle-même.
  bool get hasWeightGap => weightGrams != declaredGrams;

  /// Le contrôle au guichet a refusé le colis.
  bool get isRefused => inspectionState == 'refused';

  /// Les états du serveur cités par l'app. Les autres existent, mais
  /// aucun écran passager n'a besoin de les nommer.
  ///
  /// Attention au vocabulaire : le dossier déposé depuis l'app naît
  /// `preregistered`, et `registered` désigne au contraire un colis
  /// **déjà payé**, formellement pris en charge. La séquence du
  /// serveur est `preregistered → weighed → paid → registered →
  /// ready → …` (voir `ParcelSupervision::STATUSES`). Les confondre
  /// ferait croire qu'un colis en attente de dépôt est réglé.
  static const String preregistered = 'preregistered';
  static const String weighed = 'weighed';

  @override
  List<Object?> get props => [
    uuid,
    reference,
    trackingUrl,
    status,
    weightGrams,
    declaredGrams,
    inspectionState,
    origin,
    destination,
    senderName,
    recipientName,
    quote,
    expiresAt,
  ];
}
