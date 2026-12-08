import 'dart:typed_data';

import 'package:equatable/equatable.dart';

/// Couche DOMAIN : un document officiel du colis en PDF, tel que le
/// serveur l'a rendu.
///
/// Les octets voyagent en mémoire et partent aussitôt vers le
/// sélecteur d'enregistrement du téléphone : contrairement au billet,
/// qu'il faut pouvoir présenter à l'embarquement sans réseau, un reçu
/// de colis se range où le voyageur veut — ou ne se range pas.
class ColisPdf extends Equatable {
  const ColisPdf({required this.fileName, required this.bytes});

  /// Le nom donné par le serveur (`Content-Disposition`), ou un nom
  /// construit sur la référence quand l'en-tête manque.
  final String fileName;

  final Uint8List bytes;

  @override
  List<Object?> get props => [fileName, bytes.length];
}
