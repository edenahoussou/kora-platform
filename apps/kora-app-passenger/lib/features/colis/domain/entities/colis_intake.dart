import 'package:equatable/equatable.dart';

/// Couche DOMAIN : le dossier qu'on dépose au serveur.
///
/// C'est le contrat de `POST parcels` : tout ce que le guichet doit
/// savoir avant que le colis arrive physiquement. Le prix n'y est pas —
/// le serveur le calcule — et la référence officielle non plus : elle
/// naît au paiement, pas ici.
class ColisIntake extends Equatable {
  const ColisIntake({
    required this.depositHubUuid,
    required this.destinationHubUuid,
    required this.idempotencyKey,
    required this.weightGrams,
    required this.senderName,
    required this.recipientName,
    required this.recipientPhone,
    required this.contents,
    this.corridorUuid,
    this.senderPhone,
  });

  /// Les deux guichets, tels que les corridors les nomment.
  ///
  /// Le serveur accepte soit le corridor, soit la paire de hubs. On
  /// envoie la paire : c'est ce que le voyageur a choisi à l'écran, et
  /// le serveur retrouve le corridor lui-même.
  final String depositHubUuid;
  final String destinationHubUuid;

  /// Facultatif : renseigné quand la liaison est connue, le serveur
  /// s'en sert plutôt que de la rechercher.
  final String? corridorUuid;

  /// La clé qui rend l'appel rejouable sans créer de doublon.
  final String idempotencyKey;

  /// Le poids **déclaré**, en grammes. La balance du guichet le
  /// remplacera.
  final int weightGrams;

  final String senderName;
  final String? senderPhone;
  final String recipientName;
  final String recipientPhone;

  /// Ce que contient le colis, en clair : le guichet le contrôle au
  /// dépôt.
  final String contents;

  /// Le corps de la requête, tel que `ParcelIntakeRequest` le valide.
  Map<String, dynamic> toJson() => {
    if (corridorUuid != null) 'corridor_uuid': corridorUuid,
    'deposit_hub_uuid': depositHubUuid,
    'destination_hub_uuid': destinationHubUuid,
    'idempotency_key': idempotencyKey,
    'weight_grams': weightGrams,
    'sender_name': senderName,
    if (senderPhone != null && senderPhone!.isNotEmpty)
      'sender_phone': senderPhone,
    'recipient_name': recipientName,
    'recipient_phone': recipientPhone,
    'contents': contents,
  };

  @override
  List<Object?> get props => [
    depositHubUuid,
    destinationHubUuid,
    corridorUuid,
    idempotencyKey,
    weightGrams,
    senderName,
    senderPhone,
    recipientName,
    recipientPhone,
    contents,
  ];
}
