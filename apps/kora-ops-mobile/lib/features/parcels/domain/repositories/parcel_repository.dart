import '../../../../core/result/result.dart';
import '../entities/parcel_manifest.dart';
import '../entities/parcel_scan_direction.dart';
import '../entities/parcel_scan_outcome.dart';
import '../entities/parcel_scan_status.dart';
import '../entities/pending_parcel_scan.dart';

/// Contrat DOMAINE de la feature Colis convoyeur (MEZ-234) : lecture du
/// manifeste colis d'un départ (avec repli hors ligne) et gestion de la file
/// des scans en attente de synchronisation. Le scan lui-même (choix de
/// l'action, idempotence, envoi) est ajouté à l'étape suivante ; le socle
/// de données l'accueille déjà (`parcel_scan_operations`).
abstract class ParcelRepository {
  /// Manifeste colis du départ : tente le réseau, met le résultat en cache,
  /// et retombe sur la dernière copie connue si le réseau est injoignable.
  /// Échec seulement si ni le réseau ni le cache ne répondent.
  Future<Result<ParcelManifest>> loadManifest(String departureUuid);

  /// Enregistre un scan de colis pour [departureUuid] à l'arrêt [stopUuid]
  /// (celui où le bus se trouve réellement, confirmé par le convoyeur — jamais
  /// recopié en silence). Génère `operation_uuid` et `observed_at` une seule
  /// fois et les **persiste avant l'envoi** : une réponse perdue ne crée ni
  /// doublon ni conflit (rejeu à l'identique). Hors ligne, le scan reste en
  /// file (« à synchroniser »), jamais annoncé « chargé ». Un double appui ou
  /// double scan ne crée pas de seconde opération.
  Future<ParcelScanOutcome> recordScan({
    required String departureUuid,
    required String reference,
    required String stopUuid,
    required ParcelScanDirection direction,
  });

  /// Tous les scans en attente de synchronisation, tous départs confondus.
  Future<List<PendingParcelScan>> listPending();

  /// Nombre de scans en attente pour un départ.
  Future<int> pendingCount(String departureUuid);

  /// Nombre total de scans en attente — à ajouter au total de l'écran de
  /// synchronisation.
  Future<int> totalPendingCount();

  /// Répercute en local le résultat serveur d'un scan rejoué (accepté,
  /// conflit ou rejet). Silencieux si l'opération est inconnue localement.
  Future<void> applySyncResult({
    required String operationUuid,
    required ParcelScanSyncStatus syncStatus,
    ParcelScanStatus? resultStatus,
    String? reasonCode,
    String? message,
  });
}
