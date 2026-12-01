import 'package:dio/dio.dart';

import '../../../../core/constants/api_constants.dart';
import '../../../../core/network/api_json.dart';
import '../../domain/entities/colis_corridor.dart';
import '../../domain/entities/colis_intake.dart';
import '../../domain/entities/colis_parcel.dart';
import '../../domain/entities/colis_quote.dart';
import '../models/colis_corridor_model.dart';
import '../models/colis_parcel_model.dart';
import '../models/colis_quote_model.dart';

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
}
