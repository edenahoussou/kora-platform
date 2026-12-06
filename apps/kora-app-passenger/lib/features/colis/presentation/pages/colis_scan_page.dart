import 'package:flutter/material.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:mobile_scanner/mobile_scanner.dart';

import '../../../../core/l10n/app_localization.dart';
import '../../domain/entities/colis_reference.dart';

/// Le scan du QR d'une étiquette Colis.
///
/// Se referme en rendant la **référence** lue, jamais la charge brute :
/// l'étiquette porte l'URL de suivi public, et c'est [ColisReference]
/// qui en extrait `KC-AAAAMMJJ-NNNNN`. Un code qui n'est pas une
/// étiquette KORA — le QR d'un paquet de biscuits, un lien de partage
/// opaque — ne ferme pas l'écran : la caméra continue, et un mot le dit.
/// Fermer sur un code illisible obligerait à tout reprendre.
///
/// Rend `null` quand le voyageur renonce.
class ColisScanPage extends StatefulWidget {
  const ColisScanPage({super.key});

  @override
  State<ColisScanPage> createState() => _ColisScanPageState();
}

class _ColisScanPageState extends State<ColisScanPage> {
  final _controller = MobileScannerController(
    // Un même code reste dans le cadre plusieurs secondes : sans ça, la
    // caméra le rendrait vingt fois.
    detectionSpeed: DetectionSpeed.noDuplicates,
    formats: const [BarcodeFormat.qrCode],
  );

  /// Un seul résultat retenu : la caméra scanne encore pendant que
  /// `Navigator.pop` s'exécute.
  var _handled = false;

  /// Un code lu, mais qui n'est pas une étiquette KORA.
  var _foreign = false;

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  void _onDetect(BarcodeCapture capture) {
    if (_handled) return;

    for (final barcode in capture.barcodes) {
      final raw = barcode.rawValue;
      if (raw == null || raw.isEmpty) continue;

      final reference = ColisReference.fromScan(raw);
      if (reference == null) continue;

      _handled = true;
      Navigator.of(context).pop(reference);

      return;
    }

    // Rien d'exploitable dans ce cadre : on le dit, sans fermer.
    if (!_foreign && mounted) setState(() => _foreign = true);
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;

    return Scaffold(
      backgroundColor: Colors.black,
      body: Stack(
        fit: StackFit.expand,
        children: [
          MobileScanner(
            controller: _controller,
            onDetect: _onDetect,
            errorBuilder: (context, error) => _Unavailable(
              message: switch (error.errorCode) {
                MobileScannerErrorCode.permissionDenied =>
                  l10n.colisScanNoPermission,
                _ => l10n.colisScanUnavailable,
              },
            ),
          ),
          const _Viewfinder(),
          SafeArea(
            child: Padding(
              padding: const EdgeInsets.all(AppSpacing.md),
              child: Row(
                children: [
                  _Round(
                    icon: Icons.close_rounded,
                    onPressed: () => Navigator.of(context).pop(),
                  ),
                  const Spacer(),
                  ValueListenableBuilder<MobileScannerState>(
                    valueListenable: _controller,
                    builder: (context, state, _) => _Round(
                      icon: state.torchState == TorchState.on
                          ? Icons.flash_on_rounded
                          : Icons.flash_off_rounded,
                      onPressed: () => unawaitedTorch(_controller),
                    ),
                  ),
                ],
              ),
            ),
          ),
          Positioned(
            bottom: AppSpacing.xl,
            left: AppSpacing.lg,
            right: AppSpacing.lg,
            child: Text(
              _foreign ? l10n.colisScanForeign : l10n.colisScanHint,
              textAlign: TextAlign.center,
              style: TextStyle(
                color: _foreign ? AppColors.gold : Colors.white,
                fontSize: 14,
                fontWeight: FontWeight.w700,
              ),
            ),
          ),
        ],
      ),
    );
  }

  /// La torche est asynchrone et son échec ne concerne pas le voyageur :
  /// un téléphone sans flash ne doit pas faire remonter une exception
  /// au milieu d'un scan.
  static void unawaitedTorch(MobileScannerController controller) {
    controller.toggleTorch().ignore();
  }
}

/// Le cadre doré : il dit où viser, et rien d'autre.
class _Viewfinder extends StatelessWidget {
  const _Viewfinder();

  @override
  Widget build(BuildContext context) => IgnorePointer(
    child: Center(
      child: Container(
        width: 250,
        height: 250,
        decoration: BoxDecoration(
          border: Border.all(color: AppColors.gold, width: 3),
          borderRadius: BorderRadius.circular(16),
        ),
      ),
    ),
  );
}

/// La caméra refusée ou absente : on le dit, et on laisse la saisie
/// manuelle de la référence faire le travail.
class _Unavailable extends StatelessWidget {
  const _Unavailable({required this.message});

  final String message;

  @override
  Widget build(BuildContext context) => ColoredBox(
    color: Colors.black,
    child: Center(
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.lg),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            const Icon(Icons.no_photography_outlined, color: Colors.white54),
            const SizedBox(height: AppSpacing.md),
            Text(
              message,
              textAlign: TextAlign.center,
              style: const TextStyle(color: Colors.white, fontSize: 14),
            ),
          ],
        ),
      ),
    ),
  );
}

class _Round extends StatelessWidget {
  const _Round({required this.icon, required this.onPressed});

  final IconData icon;
  final VoidCallback onPressed;

  @override
  Widget build(BuildContext context) => Material(
    color: Colors.black.withValues(alpha: 0.45),
    shape: const CircleBorder(),
    child: IconButton(
      icon: Icon(icon, color: Colors.white),
      onPressed: onPressed,
    ),
  );
}
