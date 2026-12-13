/// Pièce d'identité présentée à la frontière. `wire` est la valeur
/// attendue par le serveur (mêmes codes que l'app passager).
///
/// Utilisée par la vente guichet : le voyageur figure ensuite au
/// manifeste frontière.
enum TravelDocumentType {
  nationalId('national_id'),
  biometricCard('biometric_card'),
  passport('passport'),
  consularCard('consular_card');

  const TravelDocumentType(this.wire);

  final String wire;
}
