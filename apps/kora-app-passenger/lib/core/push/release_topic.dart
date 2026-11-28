import '../env/app_env.dart';

/// Le topic des annonces de version, tel que le serveur l'adresse.
///
/// `passenger-{plateforme}-{prod|staging}` : contrat figé avec le
/// back-end, qui envoie ses campagnes sur ce nom exactement.
///
/// L'app s'abonne à **celui de sa plateforme et de son environnement**,
/// et à aucun autre. Sans cette séparation, un envoi de recette
/// réveillerait les appareils de production — et une annonce destinée à
/// iOS arriverait sur Android, où Google Play fait déjà le travail.
String releaseTopic({
  required String platform,
  required Environment environment,
}) {
  // Le développement tape sur le serveur de recette : ses installations
  // appartiennent donc au même topic, sinon leurs abonnements
  // viseraient un topic que personne n'alimente.
  final scope = environment == Environment.prod ? 'prod' : 'staging';

  return 'passenger-$platform-$scope';
}
