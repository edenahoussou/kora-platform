import 'package:equatable/equatable.dart';

/// Couche DOMAIN : ce que coûte un envoi, calculé par le serveur.
///
/// **L'app ne calcule aucun prix.** Le tarif dépend du corridor, de la
/// grille en vigueur et de la TVA, trois choses que seul le serveur
/// connaît et qui changent sans que l'app soit republiée. Elle les lit,
/// les affiche, et ne les recompose jamais.
class ColisQuote extends Equatable {
  const ColisQuote({
    required this.total,
    required this.net,
    required this.tax,
    required this.currency,
    required this.weightGrams,
    required this.estimated,
  });

  /// Le montant TTC, dans la plus petite unité de la devise.
  final int total;

  /// Hors taxe, puis la taxe : le reçu les distingue.
  final int net;
  final int tax;

  final String currency;

  /// Le poids sur lequel ce prix a été calculé. Tant qu'il vient de la
  /// déclaration et non de la balance du guichet, [estimated] est vrai.
  final int weightGrams;

  /// Vrai tant que le colis n'a pas été pesé : le prix peut encore
  /// changer, et l'écran doit le dire.
  final bool estimated;

  @override
  List<Object?> get props => [
    total,
    net,
    tax,
    currency,
    weightGrams,
    estimated,
  ];
}
