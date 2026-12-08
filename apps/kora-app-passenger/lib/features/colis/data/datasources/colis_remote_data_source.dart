import 'dart:typed_data';

import 'package:dio/dio.dart';

import '../../../../core/constants/api_constants.dart';
import '../../../../core/env/app_env.dart';
import '../../../../core/network/api_json.dart';
import '../../../../core/utils/pdf_response.dart';
import '../../../payment/data/models/payment_attempt_model.dart';
import '../../../payment/data/models/payment_catalog_model.dart';
import '../../../payment/domain/entities/payment_attempt.dart';
import '../../../payment/domain/entities/payment_catalog.dart';
import '../../domain/entities/colis_corridor.dart';
import '../../domain/entities/colis_document.dart';
import '../../domain/entities/colis_intake.dart';
import '../../domain/entities/colis_parcel.dart';
import '../../domain/entities/colis_pdf.dart';
import '../../domain/entities/colis_quote.dart';
import '../../domain/entities/colis_tracking.dart';
import '../models/colis_corridor_model.dart';
import '../models/colis_document_model.dart';
import '../models/colis_parcel_model.dart';
import '../models/colis_quote_model.dart';
import '../models/colis_tracking_model.dart';

/// Couche DATA : l'API Colis, côté passager.
///
/// Elle remplace progressivement les simulations de
/// `colis_network_mock.dart`. Le branchement se fait écran par écran, et
/// cette classe grandira au même rythme : corridors d'abord, puisque
/// tout le parcours en dépend.
abstract class ColisRemoteDataSource {
  Future<List<ColisCorridor>> corridors();

  Future<ColisQuote> quote({
    required String corridorUuid,
    required int weightGrams,
  });

  Future<ColisParcel> preregister(ColisIntake intake);

  Future<ColisParcel> parcel(String uuid);

  Future<List<ColisParcel>> parcels();

  Future<ColisTracking> tracking(String reference);

  Future<PaymentCatalog> paymentMethods(String parcelUuid);

  Future<PaymentAttempt> pay({
    required String parcelUuid,
    required String method,
    required int amount,
    required String idempotencyKey,
    String? provider,
    String? network,
    String? payerPhone,
    int? walletAmount,
    int? pointsAmount,
  });

  Future<PaymentAttempt> paymentStatus({
    required String parcelUuid,
    required String paymentUuid,
  });

  Future<PaymentAttempt> verifyPayment({
    required String parcelUuid,
    required String paymentUuid,
    String? transactionId,
  });

  Future<ColisDocument> document(String parcelUuid, {required String kind});

  Future<ColisPdf> documentPdf(String parcelUuid, {required String kind});

  Future<String> reportIncident({
    required String parcelUuid,
    required String kind,
    required String description,
    String? idempotencyKey,
  });

  Future<ColisParcel> cancel(String parcelUuid);

  Future<String> share(String parcelUuid);

  Future<void> revokeShare(String parcelUuid);
}

class ColisRemoteDataSourceImpl implements ColisRemoteDataSource {
  const ColisRemoteDataSourceImpl(this._dio);

  final Dio _dio;

  /// `GET parcels/corridors` : les liaisons ouvertes au dépôt.
  ///
  /// Route **publique** : elle répond avant toute connexion, ce qui
  /// permet d'annoncer le réseau à quelqu'un qui n'a pas encore de
  /// compte. Elle est limitée à 30 appels par minute — l'écran la lit
  /// une fois, pas à chaque frappe.
  @override
  Future<List<ColisCorridor>> corridors() async {
    final response = await _dio.get<dynamic>(ApiConstants.parcelCorridors);

    return [
      for (final corridor in ApiJson.list(response.data))
        ?ColisCorridorModel(corridor).toEntity(),
    ];
  }

  /// `POST parcels/quote` : ce que coûterait l'envoi, au poids déclaré.
  ///
  /// Le serveur connaît la grille en vigueur et la TVA ; l'app ne
  /// recompose jamais ce calcul. Le prix reste **estimatif** tant que le
  /// guichet n'a pas pesé.
  @override
  Future<ColisQuote> quote({
    required String corridorUuid,
    required int weightGrams,
  }) async {
    final response = await _dio.post<dynamic>(
      ApiConstants.parcelQuoteV1,
      data: {'corridor_uuid': corridorUuid, 'weight_grams': weightGrams},
    );

    final quote = ColisQuoteModel(
      ApiJson.map(ApiJson.map(response.data)['data']),
    ).toEntity();

    if (quote == null) throw const FormatException('devis sans montant');

    return quote;
  }

  /// `POST parcels` : dépose le dossier, avant que le colis n'arrive.
  ///
  /// Rejouable : la clé d'idempotence portée par [intake] fait qu'un
  /// second appel rend le même dossier au lieu d'en créer un autre. Le
  /// serveur répond 201 la première fois, 200 ensuite — l'app n'a pas à
  /// les distinguer.
  @override
  Future<ColisParcel> preregister(ColisIntake intake) async {
    final response = await _dio.post<dynamic>(
      ApiConstants.parcels,
      data: intake.toJson(),
    );

    final parcel = ColisParcelModel(
      ApiJson.map(ApiJson.map(response.data)['data']),
    ).toEntity();

    if (parcel == null) throw const FormatException('colis sans identifiant');

    return parcel;
  }

  /// `GET parcels/{uuid}` : où en est le dossier, après le guichet.
  ///
  /// L'app relit le colis plutôt que de supposer : le poids vient de la
  /// balance, l'issue du contrôle de l'agent, et le devis du serveur.
  /// Tant que la pesée n'a pas eu lieu, la réponse le dit — elle ne
  /// porte simplement pas encore de devis.
  @override
  Future<ColisParcel> parcel(String uuid) async {
    final response = await _dio.get<dynamic>(ApiConstants.parcel(uuid));

    final parcel = ColisParcelModel(
      ApiJson.map(ApiJson.map(response.data)['data']),
    ).toEntity();

    if (parcel == null) throw const FormatException('colis sans identifiant');

    return parcel;
  }

  /// `GET parcels` : les envois du titulaire, les plus récents d'abord.
  ///
  /// La réponse est paginée côté serveur (25 par page). L'app lit la
  /// première page : « mes envois » montre ce qui est en cours, pas une
  /// archive.
  @override
  Future<List<ColisParcel>> parcels() async {
    final response = await _dio.get<dynamic>(ApiConstants.parcelsList);

    return [
      for (final parcel in ApiJson.list(response.data))
        ?ColisParcelModel(parcel).toEntity(),
    ];
  }

  /// `GET parcels/tracking/{reference}` : le suivi public.
  ///
  /// Route **publique**, limitée à 15 appels par minute, et sans aucune
  /// donnée personnelle. Une référence inconnue répond 404, que le
  /// dépôt traduira en échec métier.
  @override
  Future<ColisTracking> tracking(String reference) async {
    // La route impose `KC-[0-9]{8}-[0-9]{5}` et ne tolère pas les
    // minuscules : une référence recopiée d'un SMS en bas de casse
    // recevrait un 404 qui se lirait comme « colis inconnu ». On
    // normalise ici, pour que tout appelant en profite.
    final response = await _dio.get<dynamic>(
      ApiConstants.parcelTrackingByReference(reference.trim().toUpperCase()),
    );

    final tracking = ColisTrackingModel(
      ApiJson.map(ApiJson.map(response.data)['data']),
    ).toEntity();

    if (tracking == null) throw const FormatException('suivi sans référence');

    return tracking;
  }

  /// `GET parcels/{uuid}/payment-methods` : ce que le serveur accepte
  /// pour cet envoi-là.
  ///
  /// Le catalogue n'est pas celui du billet : il dépend du pays du hub
  /// de dépôt, et le Wallet n'apparaît que si le corridor autorise
  /// l'encaissement au guichet. Le demander une fois pour toutes serait
  /// une erreur.
  @override
  Future<PaymentCatalog> paymentMethods(String parcelUuid) async {
    final response = await _dio.get<dynamic>(
      ApiConstants.parcelPaymentMethods(parcelUuid),
    );

    return PaymentCatalogModel.fromJson(
      ApiJson.map(ApiJson.map(response.data)['data']),
    ).toEntity();
  }

  /// `POST parcels/{uuid}/payments` : règle l'envoi.
  ///
  /// Le montant est **celui du serveur**, relu sur le colis : l'app ne
  /// le recompose pas, elle le renvoie. Le serveur refuse d'ailleurs un
  /// montant qui ne correspond pas à la charge en cours.
  ///
  /// La clé d'idempotence est obligatoire ici, contrairement au billet :
  /// un double appui sur « Payer » ne doit jamais ouvrir deux
  /// encaissements.
  @override
  Future<PaymentAttempt> pay({
    required String parcelUuid,
    required String method,
    required int amount,
    required String idempotencyKey,
    String? provider,
    String? network,
    String? payerPhone,
    int? walletAmount,
    int? pointsAmount,
  }) async {
    final response = await _dio.post<dynamic>(
      ApiConstants.parcelPayments(parcelUuid),
      data: {
        'idempotency_key': idempotencyKey,
        'method': method,
        'amount': amount,
        // Omis quand ils sont nuls : le serveur distingue « pas de
        // Wallet dans ce paiement » de « zéro franc de Wallet », et
        // refuse un encaisseur sur un paiement réglé au solde.
        'provider': ?provider,
        'mobile_money_network': ?network,
        'payer_phone': ?payerPhone,
        'wallet_amount': ?walletAmount,
        'points_amount': ?pointsAmount,
      },
    );

    return PaymentAttemptModel.fromJson(
      ApiJson.map(ApiJson.map(response.data)['data']),
    ).toEntity();
  }

  /// `GET parcels/{uuid}/payments/{payment}` : l'état connu, sans rien
  /// demander au prestataire. C'est la relecture de la boucle d'attente.
  @override
  Future<PaymentAttempt> paymentStatus({
    required String parcelUuid,
    required String paymentUuid,
  }) async {
    final response = await _dio.get<dynamic>(
      ApiConstants.parcelPayment(parcelUuid, paymentUuid),
    );

    return PaymentAttemptModel.fromJson(
      ApiJson.map(ApiJson.map(response.data)['data']),
    ).toEntity();
  }

  /// `POST …/verify` : demande au serveur d'interroger le prestataire
  /// maintenant.
  ///
  /// Réservé au geste explicite du voyageur (« J'ai payé ») : la boucle
  /// automatique passe par [paymentStatus], moins coûteuse pour un
  /// prestataire qui impose ses propres limites d'appel.
  @override
  Future<PaymentAttempt> verifyPayment({
    required String parcelUuid,
    required String paymentUuid,
    String? transactionId,
  }) async {
    final response = await _dio.post<dynamic>(
      ApiConstants.parcelPaymentVerify(parcelUuid, paymentUuid),
      data: transactionId == null ? null : {'transaction_id': transactionId},
    );

    return PaymentAttemptModel.fromJson(
      ApiJson.map(ApiJson.map(response.data)['data']),
    ).toEntity();
  }

  /// `GET parcels/{uuid}/documents` : étiquette ou reçu.
  ///
  /// Le reçu n'est rendu qu'à l'expéditeur, et seulement une fois la
  /// référence émise : avant paiement, le serveur répond 409.
  @override
  Future<ColisDocument> document(
    String parcelUuid, {
    required String kind,
  }) async {
    final response = await _dio.get<dynamic>(
      ApiConstants.parcelDocuments(parcelUuid),
      queryParameters: {'kind': kind},
    );

    final document = ColisDocumentModel(
      ApiJson.map(ApiJson.map(response.data)['data']),
    ).toEntity();

    if (document == null) throw const FormatException('document illisible');

    return document;
  }

  /// `GET parcels/{uuid}/receipt.pdf` et `label.pdf` : le document
  /// officiel en PDF, octet pour octet.
  ///
  /// Le serveur le compose lui-même — montants, mentions fiscales, QR
  /// de suivi. L'app ne le recompose pas : un reçu dessiné localement
  /// ne vaudrait rien devant un litige, et divergerait le jour où la
  /// TVA change.
  @override
  Future<ColisPdf> documentPdf(
    String parcelUuid, {
    required String kind,
  }) async {
    final path = switch (kind) {
      'label' => ApiConstants.parcelLabelPdf(parcelUuid),
      'receipt' => ApiConstants.parcelReceiptPdf(parcelUuid),
      _ => throw ArgumentError.value(kind, 'kind', 'genre sans PDF'),
    };

    final response = await _dio.get<List<int>>(
      path,
      options: Options(
        // Le flux binaire tel quel : décodé en texte, un PDF est
        // corrompu.
        responseType: ResponseType.bytes,
        // Plus large que le délai commun : le serveur compose le
        // document à la volée, et un reçu coupé à quinze secondes
        // serait perdu alors qu'il arrivait.
        receiveTimeout: const Duration(seconds: 60),
        headers: const {'Accept': 'application/pdf'},
      ),
    );

    final bytes = Uint8List.fromList(response.data ?? const []);
    if (!PdfResponse.isPdf(bytes)) {
      throw const FormatException('La réponse n’est pas un PDF.');
    }

    return ColisPdf(
      fileName: PdfResponse.safeFileName(
        PdfResponse.fileNameOf(response.headers.value('content-disposition')),
        fallback: 'KORA-$kind.pdf',
      ),
      bytes: bytes,
    );
  }

  /// `POST parcels/{uuid}/incidents` : ouvre un signalement.
  ///
  /// Un signalement ouvert depuis l'app n'est **jamais bloquant** : le
  /// serveur force le drapeau, seul le guichet peut retenir un colis.
  /// La clé d'idempotence évite d'ouvrir deux dossiers pour une seule
  /// réclamation.
  @override
  Future<String> reportIncident({
    required String parcelUuid,
    required String kind,
    required String description,
    String? idempotencyKey,
  }) async {
    final response = await _dio.post<dynamic>(
      ApiConstants.parcelIncidents(parcelUuid),
      data: {
        'kind': kind,
        'description': description,
        'idempotency_key': ?idempotencyKey,
      },
    );

    final uuid = ApiJson.string(
      ApiJson.map(ApiJson.map(response.data)['data'])['uuid'],
    );

    if (uuid.isEmpty) throw const FormatException('signalement sans dossier');

    return uuid;
  }

  /// `POST parcels/{uuid}/cancel` : abandonne un envoi encore
  /// pré-enregistré.
  ///
  /// Le serveur refuse (409) dès que le colis est inspecté, payé,
  /// affecté ou remis : on n'annule que ce qui n'a pas commencé.
  @override
  Future<ColisParcel> cancel(String parcelUuid) async {
    final response = await _dio.post<dynamic>(
      ApiConstants.parcelCancel(parcelUuid),
    );

    final parcel = ColisParcelModel(
      ApiJson.map(ApiJson.map(response.data)['data']),
    ).toEntity();

    if (parcel == null) throw const FormatException('colis sans identifiant');

    return parcel;
  }

  /// `POST parcels/{uuid}/share` : un lien de suivi révocable.
  ///
  /// Le serveur rend un chemin relatif ; on le rattache au domaine
  /// pour en faire un lien qu'on peut coller dans un message. Chaque
  /// appel invalide le lien précédent — c'est voulu : un lien qui
  /// traîne se révoque en en émettant un autre.
  @override
  Future<String> share(String parcelUuid) async {
    final response = await _dio.post<dynamic>(
      ApiConstants.parcelShare(parcelUuid),
    );

    final path = ApiJson.string(
      ApiJson.map(ApiJson.map(response.data)['data'])['path'],
    );

    if (path.isEmpty) throw const FormatException('partage sans lien');

    return '${AppEnv.current.apiBaseUrl}$path';
  }

  /// `DELETE parcels/{uuid}/share` : coupe le lien sur-le-champ.
  @override
  Future<void> revokeShare(String parcelUuid) =>
      _dio.delete<dynamic>(ApiConstants.parcelShare(parcelUuid));
}
