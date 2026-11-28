import 'package:dio/dio.dart';

import '../../../../core/constants/api_constants.dart';
import '../../../../core/network/api_json.dart';
import '../../domain/entities/colis_corridor.dart';
import '../models/colis_corridor_model.dart';

/// Couche DATA : l'API Colis, côté passager.
///
/// Elle remplace progressivement les simulations de
/// `colis_network_mock.dart`. Le branchement se fait écran par écran, et
/// cette classe grandira au même rythme : corridors d'abord, puisque
/// tout le parcours en dépend.
abstract class ColisRemoteDataSource {
  Future<List<ColisCorridor>> corridors();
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
}
