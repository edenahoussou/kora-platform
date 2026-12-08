import 'package:file_saver/file_saver.dart';
import 'package:printing/printing.dart';

import '../../domain/entities/colis_pdf.dart';

/// Ce que le voyageur fait du PDF officiel d'un colis, avec les
/// capacités natives du téléphone. Le fichier est toujours celui du
/// serveur, octet pour octet.
abstract final class ColisPdfActions {
  /// Une copie là où le voyageur choisit : Téléchargements, Drive, une
  /// clé USB. `false` quand il referme le sélecteur sans rien
  /// enregistrer — ce n'est pas un échec, et rien ne doit s'en
  /// plaindre.
  static Future<bool> save(ColisPdf pdf) async {
    final path = await FileSaver.instance.saveAs(
      // Le sélecteur ajoute l'extension : la laisser dans le nom
      // donnerait `recu.pdf.pdf`.
      name: _withoutExtension(pdf.fileName),
      bytes: pdf.bytes,
      fileExtension: 'pdf',
      mimeType: MimeType.pdf,
    );

    return path != null;
  }

  /// Le sélecteur de partage du système : WhatsApp, courriel, Drive…
  static Future<void> share(ColisPdf pdf) =>
      Printing.sharePdf(bytes: pdf.bytes, filename: pdf.fileName);

  static String _withoutExtension(String name) =>
      name.toLowerCase().endsWith('.pdf')
      ? name.substring(0, name.length - 4)
      : name;
}
