import 'dart:typed_data';

import 'package:dio/dio.dart';

import '../../../../core/constants/api_constants.dart';
import '../../../../core/utils/pdf_response.dart';

/// Le PDF tel que l'API le rend : ses octets, et le nom qu'elle lui donne.
class TicketPdfPayload {
  const TicketPdfPayload({required this.bytes, this.fileName});

  final Uint8List bytes;

  /// `null` quand la réponse ne porte pas de `Content-Disposition`.
  final String? fileName;
}

/// Couche DATA : le téléchargement du PDF officiel d'un billet.
///
/// `GET /api/v1/tickets/{uuid}/pdf`, livré par MEZ-82 : le document que le
/// backend génère pour le web et WhatsApp, octet pour octet. Comme les autres sources, celle-ci laisse remonter les
/// `DioException` : c'est le dépôt qui les traduit.
class TicketDocumentRemoteDataSource {
  const TicketDocumentRemoteDataSource(this._dio);

  final Dio _dio;

  /// Plus large que le délai commun de quinze secondes : le backend génère
  /// le PDF à la volée (QR, segments, mise en page), et un billet coupé à
  /// quinze secondes serait perdu alors qu'il arrivait.
  static const Duration receiveTimeout = Duration(seconds: 60);

  Future<TicketPdfPayload> download(String ticketId) async {
    final response = await _dio.get<List<int>>(
      ApiConstants.ticketPdf(ticketId),
      options: Options(
        // Le flux binaire tel quel : décodé en texte, un PDF est corrompu.
        responseType: ResponseType.bytes,
        receiveTimeout: receiveTimeout,
        headers: const {'Accept': 'application/pdf'},
      ),
    );

    final bytes = Uint8List.fromList(response.data ?? const []);

    // Un proxy, une page d'erreur HTML servie en 200 : sans cette
    // vérification, le voyageur enregistrerait un fichier qui ne s'ouvre
    // pas, et le croirait valable jusqu'à l'embarquement.
    if (!isPdf(bytes)) {
      throw const FormatException('La réponse n’est pas un PDF.');
    }

    return TicketPdfPayload(
      bytes: bytes,
      fileName: fileNameOf(response.headers.value('content-disposition')),
    );
  }

  /// Un PDF commence par `%PDF-`. Voir [PdfResponse.isPdf], partagé
  /// avec le téléchargement des reçus Colis.
  static bool isPdf(List<int> bytes) => PdfResponse.isPdf(bytes);

  /// Le nom de fichier d'un en-tête `Content-Disposition`. Voir
  /// [PdfResponse.fileNameOf].
  static String? fileNameOf(String? header) => PdfResponse.fileNameOf(header);
}
