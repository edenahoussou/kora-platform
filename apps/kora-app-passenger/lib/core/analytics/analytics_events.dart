/// Contrat d'événements analytics partagé avec le backend (MEZ-183).
///
/// Les noms viennent du catalogue proposé par Banel sur MEZ-183 (24 déc.).
///
/// **L'app n'émet QUE les événements marqués « App et web »** de ce catalogue :
/// [searchPerformed] et [paymentMethodSelected]. Tous les événements de
/// vente/paiement confirmés — `payment_attempted`, `payment_failed`,
/// `bus_booking_paid`, `bus_ticket_issued`, `parcel_preregistered`,
/// `parcel_weighed`, `parcel_paid` — sont émis par **Laravel** après validation
/// de la transaction, dédupliqués. L'app ne doit pas les émettre : « la
/// confirmation de vente vient du serveur » (MEZ-184).
///
/// La validation finale des noms est en cours côté MEZ-183 (question ouverte de
/// Banel à Kévine). Tout changement doit rester synchronisé des deux côtés.
class AnalyticsEvents {
  const AnalyticsEvents._();

  /// `search_performed` — une recherche est lancée, avec le nombre de
  /// résultats. Émis par l'app et par le web.
  static const String searchPerformed = 'search_performed';

  /// `payment_method_selected` — le client choisit (ou rechange) un moyen
  /// parmi ceux proposés. Émis par l'app et par le web.
  static const String paymentMethodSelected = 'payment_method_selected';

  // --- Proposition côté app, à valider avec MEZ-183 ---

  /// `payment_methods_presented` — les moyens réellement présentés au client.
  ///
  /// Hors catalogue de Banel : proposé pour couvrir l'exigence MEZ-184
  /// « enregistrer les moyens effectivement présentés ». À confirmer avant
  /// de l'émettre.
  static const String paymentMethodsPresented = 'payment_methods_presented';
}

/// Clés de propriétés communes aux événements analytics.
///
/// **Aucune donnée personnelle ni sensible** ne doit transiter dans une
/// propriété : jamais de nom, téléphone, e-mail, référence de colis, numéro de
/// carte, solde, code, référence du prestataire ni texte d'erreur brut
/// (MEZ-184 / MEZ-183). On ne transmet que des catégories stables.
class AnalyticsProps {
  const AnalyticsProps._();

  /// Surface émettrice. Toujours [surfaceApp] côté mobile.
  static const String surface = 'surface';

  /// Valeur de [surface] pour l'app passager.
  static const String surfaceApp = 'app';

  /// Environnement : `dev` | `staging` | `production`.
  static const String environment = 'environment';

  /// Identifiant de parcours **anonyme** : la clé opaque qui relie les
  /// événements app et serveur d'un même parcours (MEZ-183). Ne contient
  /// aucune donnée personnelle.
  static const String journeyId = 'journey_id';

  /// Catégorie stable du moyen de paiement (jamais le libellé affiché brut).
  static const String paymentMethod = 'payment_method';

  /// Catégorie stable du prestataire de paiement.
  static const String paymentProvider = 'payment_provider';

  /// Nombre de résultats renvoyés par une recherche.
  static const String resultCount = 'result_count';

  /// Catégories des moyens de paiement présentés (liste).
  static const String presentedMethods = 'presented_methods';
}
