/// Pièce d'identité présentée à la frontière. `wire` est la valeur
/// attendue par le serveur (mêmes codes que l'app passager).
///
/// Partagée par la vente guichet et la vente à bord : les deux parcours
/// remplissent le même manifeste frontière.
enum TravelDocumentType {
  nationalId('national_id'),
  biometricCard('biometric_card'),
  passport('passport'),
  consularCard('consular_card');

  const TravelDocumentType(this.wire);

  final String wire;
}
