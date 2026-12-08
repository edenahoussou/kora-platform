import 'package:equatable/equatable.dart';

import 'colis_quote.dart';
import 'colis_tracking.dart';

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
    this.direction,
    this.lineName,
    this.lastSeenCity,
    this.eta,
    this.trackingUpdatedAt,
    this.withdrawBy,
    this.destinationHubName,
    this.destinationHubCity,
    this.depositHubName,
    this.depositHubCity,
    this.incidentOpen = false,
    this.timeline = const [],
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
  final String? senderName;
  final String? recipientName;

  /// `outgoing` si le compte expédie, `incoming` s'il attend le colis.
  ///
  /// C'est le **serveur** qui tranche, avec la règle d'accès qu'il
  /// applique déjà : expéditeur par son identifiant, destinataire par
  /// l'empreinte de son téléphone vérifié. L'app comparait les noms
  /// faute de mieux, et se trompait sur deux homonymes.
  final String? direction;

  /// La ligne qui porte le colis, quand un départ lui est affecté.
  final String? lineName;

  /// La dernière ville où un pointage a eu lieu.
  final String? lastSeenCity;

  /// L'arrivée estimée, telle que le départ affecté la donne.
  final DateTime? eta;

  /// Quand la position du car a été relevée pour la dernière fois.
  final DateTime? trackingUpdatedAt;

  /// La date au-delà de laquelle le colis repart vers l'expéditeur.
  final DateTime? withdrawBy;

  /// Le comptoir où le colis est mis à disposition.
  final String? destinationHubName;
  final String? destinationHubCity;

  /// Le comptoir où il a été déposé.
  final String? depositHubName;
  final String? depositHubCity;

  /// Le comptoir de retrait, tel qu'on le dit à voix haute : le nom du
  /// hub, et la ville quand elle ne s'y trouve pas déjà.
  String? get destinationHubLabel =>
      _hubLabel(destinationHubName, destinationHubCity);

  /// Le comptoir de dépôt, formé de la même façon.
  String? get depositHubLabel => _hubLabel(depositHubName, depositHubCity);

  static String? _hubLabel(String? name, String? city) {
    if (name == null || name.isEmpty) return city;
    if (city == null || city.isEmpty || name.contains(city)) return name;

    return '$name · $city';
  }

  /// Un incident non résolu retient le colis.
  final bool incidentOpen;

  /// Les jalons observés, du plus ancien au plus récent.
  ///
  /// Vide tant que le serveur ne les charge pas : `GET parcels` tient la
  /// liste légère et ne les joint qu'au détail d'un colis.
  final List<ColisTrackingEvent> timeline;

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

  /// L'envoi peut-il encore être abandonné ?
  ///
  /// Le serveur ne l'accepte que tant que rien n'est encaissé —
  /// `preregistered` ou `weighed` — et répond 409 partout ailleurs
  /// (`ParcelIntake::cancel`). Le CDC dit la même chose autrement :
  /// « colis annulable uniquement avant le chargement ». On n'offre
  /// donc le geste que là où il aboutit.
  bool get canCancel => status == preregistered || status == weighed;

  /// Un signalement a-t-il un dossier où s'attacher ?
  ///
  /// Le serveur refuse (409) d'ouvrir un incident sur un colis sans
  /// référence logistique : avant le paiement, il n'y a rien à
  /// instruire pour la cellule litiges.
  bool get canReportIncident => reference != null && reference!.isNotEmpty;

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
    direction,
    lineName,
    lastSeenCity,
    eta,
    trackingUpdatedAt,
    withdrawBy,
    destinationHubName,
    destinationHubCity,
    depositHubName,
    depositHubCity,
    incidentOpen,
    timeline,
  ];
}
