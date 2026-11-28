import 'package:dartz/dartz.dart';

import '../../../../core/error/failures.dart';
import '../entities/colis_corridor.dart';

/// Couche DOMAIN : ce que l'app sait demander à l'API Colis.
///
/// Le contrat grandira au fil du branchement — devis, pré-enregistrement,
/// paiement, suivi. Il commence par les corridors, parce que tout le
/// parcours en dépend : sans liaison ouverte, il n'y a ni prix à
/// calculer ni envoi à déposer.
abstract class ColisRepository {
  /// Les liaisons ouvertes au dépôt, telles que le serveur les publie.
  Future<Either<Failure, List<ColisCorridor>>> corridors();
}
