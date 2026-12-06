import 'package:share_plus/share_plus.dart';

/// Le lien de suivi, remis à la feuille de partage du système.
///
/// Même geste que le billet officiel : on passe la main aux capacités
/// natives du téléphone — WhatsApp, SMS, courriel — au lieu de copier
/// dans le presse-papiers et de laisser le voyageur ouvrir lui-même la
/// conversation puis coller.
///
/// Le billet partage un PDF (`Printing.sharePdf`) ; un suivi n'est pas
/// un fichier mais une adresse, d'où `share_plus`. Le résultat est le
/// même pour qui l'utilise : la feuille du système s'ouvre.
abstract final class ColisTrackingShare {
  /// `true` dès que le partage a quitté l'app, `false` quand la feuille
  /// a été refermée sans rien choisir — l'écran n'annonce alors aucun
  /// envoi.
  ///
  /// `unavailable` compte comme un succès : la plateforme a bien passé
  /// le relais mais ne sait pas dire à quelle application. Le traiter
  /// comme un échec ferait croire à un envoi raté sur les téléphones
  /// qui ne remontent pas l'action choisie.
  static Future<bool> send({required String message, String? subject}) async {
    final result = await SharePlus.instance.share(
      ShareParams(text: message, subject: subject),
    );

    return result.status != ShareResultStatus.dismissed;
  }
}
