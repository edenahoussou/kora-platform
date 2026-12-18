import 'dart:ui' as ui;

import 'package:flutter/services.dart';
import 'package:printing/printing.dart';
import 'package:qr_flutter/qr_flutter.dart';

import '../../../../core/exceptions/app_exceptions.dart';
import '../../domain/entities/border_manifest_payload.dart';
import '../../domain/entities/ticket_payload.dart';
import '../../domain/services/thermal_printer.dart';
import '../formatters/border_manifest_formatter.dart';
import '../formatters/ticket_formatter.dart';

/// Implémentation matérielle pilotant l'imprimante thermique 58mm intégrée
/// du terminal P501 via `MethodChannel`.
///
/// **À faire côté natif** (voir document.md § Adaptateurs P501) : enregistrer
/// un `MethodChannel` nommé [channelName] dans
/// `android/.../MainActivity.kt` et gérer :
///
/// - `printTicket` — arguments `{ "lines": List<String>, "qrData": String }` :
///   le texte est déjà formaté à 32 caractères par [TicketFormatter], le SDK
///   natif n'a qu'à l'imprimer tel quel et générer le QR à partir de
///   `qrData`.
/// - `printBorderManifest` (MEZ-94) — arguments
// ignore: unintended_html_in_doc_comment
///   `{ "lines": List<String>, "logoPng": Uint8List?, "copyNumber": int,
///   "totalCopies": int }` : imprimer d'abord le logo (`logoPng`, PNG
///   quelconque à convertir en noir et blanc, ignoré s'il est `null`), puis
///   `lines` **tel quel** (déjà formatées à 32 caractères par
///   [BorderManifestFormatter], aucune coupe ni réécriture), puis avancer
///   le papier pour la découpe. Un seul exemplaire par appel. Retourner
///   `true` **uniquement** une fois le SDK ayant confirmé la fin
///   d'impression ; sinon lever une `PlatformException` dont le `code` est
///   l'un de : `NO_PRINTER` / `PRINTER_DISCONNECTED` (imprimante absente),
///   `OUT_OF_PAPER` / `NO_PAPER` (papier), `OVERHEAT` (surchauffe) — tout
///   autre code est traité comme une erreur générique.
class P501ThermalPrinter implements ThermalPrinter {
  P501ThermalPrinter({
    MethodChannel? channel,
    Future<Uint8List?> Function()? logoLoader,
    Future<Uint8List?> Function(String data)? qrRenderer,
    Future<List<Uint8List>> Function(Uint8List pdf)? pdfRasterizer,
  }) : _channel = channel ?? const MethodChannel(channelName),
       _logoLoader = logoLoader ?? _loadDefaultLogo,
       _qrRenderer = qrRenderer ?? _renderQr,
       _pdfRasterizer = pdfRasterizer ?? _rasterizePdf;

  static const String channelName = 'kora.ops/p501_printer';

  /// Logo KORA imprimé en tête du manifeste frontière.
  static const String logoAsset = 'assets/images/kora_logo.png';

  final MethodChannel _channel;
  final Future<Uint8List?> Function() _logoLoader;

  /// Le QR code du billet en PNG : le pilote BLD imprime des images, le
  /// canal natif le place à l'emplacement `[ QR CODE ]` du ticket.
  final Future<Uint8List?> Function(String data) _qrRenderer;

  /// Les pages d'un PDF en PNG.
  final Future<List<Uint8List>> Function(Uint8List pdf) _pdfRasterizer;

  /// Résolution du rendu PDF : celle de la tête d'impression (203 dpi), le
  /// natif recadre les marges blanches puis réduit à 384 points.
  static const double _rasterDpi = 203;

  @override
  Future<bool> printDocument(Uint8List pdf) async {
    final List<Uint8List> pages;
    try {
      pages = await _pdfRasterizer(pdf);
    } on Object {
      throw const PrinterException('Le billet PDF est illisible.');
    }
    if (pages.isEmpty) {
      throw const PrinterException('Le billet PDF est vide.');
    }
    try {
      final bool? success = await _channel.invokeMethod<bool>(
        'printImages',
        <String, Object?>{'pages': pages},
      );
      return success ?? false;
    } on PlatformException catch (error) {
      throw PrinterException(
        error.message ?? 'Erreur de l\'imprimante P501.',
        _kindOf(error.code),
      );
    } on MissingPluginException {
      throw const PrinterException(
        'Canal natif P501 non implémenté sur cet appareil (MissingPluginException).',
        PrinterFailureKind.notConnected,
      );
    }
  }

  static Future<List<Uint8List>> _rasterizePdf(Uint8List pdf) async {
    final List<Uint8List> pages = <Uint8List>[];
    await for (final PdfRaster page in Printing.raster(pdf, dpi: _rasterDpi)) {
      pages.add(await page.toPng());
    }
    return pages;
  }

  @override
  Future<bool> printTicket(TicketPayload payload) async {
    final List<String> lines = TicketFormatter.format(payload);
    final Uint8List? qrPng = payload.qrData.isEmpty
        ? null
        : await _qrRenderer(payload.qrData);

    try {
      final bool? success = await _channel.invokeMethod<bool>(
        'printTicket',
        <String, Object?>{
          'lines': lines,
          'qrData': payload.qrData,
          'qrPng': qrPng,
        },
      );
      return success ?? false;
    } on PlatformException catch (error) {
      throw PrinterException(
        error.message ?? 'Erreur de l\'imprimante P501.',
        _kindOf(error.code),
      );
    } on MissingPluginException {
      throw const PrinterException(
        'Canal natif P501 non implémenté sur cet appareil (MissingPluginException).',
        PrinterFailureKind.notConnected,
      );
    }
  }

  @override
  Future<bool> printBorderManifest(
    BorderManifestPayload payload, {
    required int copyNumber,
    required int totalCopies,
  }) async {
    final List<String> lines = BorderManifestFormatter.format(
      payload,
      copyNumber: copyNumber,
      totalCopies: totalCopies,
    );
    // Un logo introuvable ne doit jamais empêcher l'impression du manifeste :
    // l'en-tête texte « KORA EXPRESS » reste imprimé dans `lines`.
    final Uint8List? logo = await _logoLoader();

    try {
      final bool? success = await _channel
          .invokeMethod<bool>('printBorderManifest', <String, Object?>{
            'lines': lines,
            'logoPng': logo,
            'copyNumber': copyNumber,
            'totalCopies': totalCopies,
          });
      return success ?? false;
    } on PlatformException catch (error) {
      throw PrinterException(
        error.message ?? 'Erreur de l\'imprimante P501.',
        _kindOf(error.code),
      );
    } on MissingPluginException {
      throw const PrinterException(
        'Canal natif P501 non implémenté sur cet appareil (MissingPluginException).',
        PrinterFailureKind.notConnected,
      );
    }
  }

  static PrinterFailureKind _kindOf(String code) => switch (code) {
    'NO_PRINTER' || 'PRINTER_DISCONNECTED' => PrinterFailureKind.notConnected,
    'OUT_OF_PAPER' || 'NO_PAPER' => PrinterFailureKind.outOfPaper,
    'OVERHEAT' => PrinterFailureKind.overheated,
    _ => PrinterFailureKind.unknown,
  };

  static Future<Uint8List?> _renderQr(String data) async {
    try {
      final ByteData? png = await QrPainter(
        data: data,
        version: QrVersions.auto,
        errorCorrectionLevel: QrErrorCorrectLevel.M,
        gapless: true,
        eyeStyle: const QrEyeStyle(
          eyeShape: QrEyeShape.square,
          color: Color(0xFF000000),
        ),
        dataModuleStyle: const QrDataModuleStyle(
          dataModuleShape: QrDataModuleShape.square,
          color: Color(0xFF000000),
        ),
      ).toImageData(280, format: ui.ImageByteFormat.png);
      return png?.buffer.asUint8List(png.offsetInBytes, png.lengthInBytes);
    } on Object {
      // QR impossible à dessiner : le billet s'imprime sans, avec son code.
      return null;
    }
  }

  static Future<Uint8List?> _loadDefaultLogo() async {
    try {
      final ByteData data = await rootBundle.load(logoAsset);
      return data.buffer.asUint8List(data.offsetInBytes, data.lengthInBytes);
    } on Object {
      return null;
    }
  }
}
