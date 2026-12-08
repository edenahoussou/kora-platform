import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../../../core/l10n/app_localization.dart';
import '../../../../core/utils/title_color.dart';
import '../../../booking/presentation/widgets/kora_qr.dart';
import '../../domain/entities/colis_document.dart';

/// Le reçu et l'étiquette, tels que le serveur les rend.
///
/// **Rien n'est composé ici.** Les montants, le statut fiscal, le code
/// de certification et la charge du QR viennent de
/// `GET parcels/{uuid}/documents`. Un reçu reconstitué par l'app ne
/// vaudrait rien devant un litige.
///
/// Le serveur ne produit pas de PDF : il rend les champs du reçu et une
/// impression ESC/POS destinée aux imprimantes du guichet. L'app
/// affiche donc le document et laisse copier ce qui se dicte — la
/// référence, le code fiscal — plutôt que de promettre un fichier qui
/// n'existe pas.
class ColisDocumentSheet extends StatelessWidget {
  const ColisDocumentSheet({
    required this.document,
    this.onDownload,
    super.key,
  });

  final ColisDocument document;

  /// Enregistre le PDF du serveur. `null` quand il n'y en a pas à
  /// attendre pour ce document.
  final Future<void> Function()? onDownload;

  static Future<void> open(
    BuildContext context,
    ColisDocument document, {
    Future<void> Function()? onDownload,
  }) => showModalBottomSheet<void>(
    context: context,
    isScrollControlled: true,
    useSafeArea: true,
    // Au-dessus de la coquille : sans cela, le bouton flottant
    // d'assistance du Scaffold d'onglets recouvre le dernier bouton
    // de la feuille.
    useRootNavigator: true,
    backgroundColor: context.koraColors.surface,
    shape: const RoundedRectangleBorder(
      borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
    ),
    builder: (_) =>
        ColisDocumentSheet(document: document, onDownload: onDownload),
  );

  Future<void> _copy(BuildContext context, String value) async {
    final confirmation = context.l10n.parcelsReferenceCopied;
    await Clipboard.setData(ClipboardData(text: value));
    if (context.mounted) KoraToaster.show(context, confirmation);
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;
    // Le QR n'appartient qu'à l'étiquette. Le serveur recopie la même
    // URL de suivi dans le reçu (`ParcelReceipts::build`), mais un reçu
    // n'est pas une étiquette : le montrer là laissait croire qu'on
    // présente sa preuve de paiement au guichet, et il arrivait sur un
    // écran de suivi où le colis est déjà suivi.
    final qr = document.kind == 'label' ? document.qrPayload : null;

    return Padding(
      padding: const EdgeInsets.fromLTRB(18, 14, 18, 24),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Center(
            child: Container(
              width: 44,
              height: 4,
              decoration: BoxDecoration(
                color: koraColors.line,
                borderRadius: BorderRadius.circular(2),
              ),
            ),
          ),
          const SizedBox(height: AppSpacing.md),
          Row(
            children: [
              Expanded(
                child: Text(
                  document.kind == 'label'
                      ? l10n.colisLabelTitle
                      : l10n.colisReceiptTitle,
                  style: TextStyle(
                    color: context.koraTitleColor,
                    fontSize: 17,
                    fontWeight: FontWeight.w900,
                  ),
                ),
              ),
              if (document.receiptStatus != null)
                KoraTag(
                  label: document.isCertified
                      ? l10n.colisReceiptCertified
                      : l10n.colisReceiptProvisional,
                  variant: document.isCertified
                      ? KoraTagVariant.success
                      : KoraTagVariant.outline,
                ),
            ],
          ),
          const SizedBox(height: AppSpacing.md),
          // Celui de l'étiquette porte l'URL de suivi public : scanné
          // au guichet comme par le destinataire, il mène au même
          // endroit.
          if (qr != null && qr.isNotEmpty) ...[
            Center(child: KoraQr(payload: qr)),
            const SizedBox(height: AppSpacing.md),
          ],
          _Row(
            label: l10n.colisReferenceLabel,
            value: document.reference,
            onCopy: () => _copy(context, document.reference),
          ),
          if (document.net case final net?) ...[
            const SizedBox(height: 9),
            _Row(label: l10n.colisQuoteNet, value: _amount(l10n, net)),
          ],
          if (document.tax case final tax?) ...[
            const SizedBox(height: 9),
            _Row(label: l10n.colisQuoteTax, value: _amount(l10n, tax)),
          ],
          if (document.total case final total?) ...[
            const SizedBox(height: 9),
            _Row(
              label: l10n.colisAmountPaid,
              value: _amount(l10n, total),
              strong: true,
            ),
          ],
          const SizedBox(height: AppSpacing.md),
          // Le PDF, quand le serveur en imprime un.
          //
          // La feuille n'affichait que les champs du reçu : les
          // montants se lisaient, mais rien ne repartait avec le
          // voyageur. Le serveur rend le document depuis MEZ-192
          // (`receipt.pdf`, `label.pdf`) — on l'enregistre tel quel,
          // au lieu de le redessiner ici.
          if (onDownload case final download?) ...[
            KoraButton(
              label: document.kind == 'label'
                  ? l10n.colisLabelPdf
                  : l10n.colisReceiptPdf,
              icon: Icons.download_rounded,
              iconPosition: KoraButtonIconPosition.edges,
              onPressed: () => unawaited(download()),
            ),
            const SizedBox(height: 9),
          ],
          KoraButton(
            label: l10n.colisCopyReference,
            icon: Icons.copy_rounded,
            variant: KoraButtonVariant.secondary,
            onPressed: () => _copy(context, document.reference),
          ),
        ],
      ),
    );
  }

  String _amount(AppLocalization l10n, int value) => l10n.colisAmount(value);
}

class _Row extends StatelessWidget {
  const _Row({
    required this.label,
    required this.value,
    this.strong = false,
    this.onCopy,
  });

  final String label;
  final String value;
  final bool strong;
  final VoidCallback? onCopy;

  @override
  Widget build(BuildContext context) {
    final koraColors = context.koraColors;

    return Row(
      children: [
        Expanded(
          child: Text(
            label,
            style: TextStyle(
              color: koraColors.textMuted,
              fontSize: 13,
              fontWeight: FontWeight.w600,
            ),
          ),
        ),
        const SizedBox(width: 10),
        Flexible(
          child: Text(
            value,
            textAlign: TextAlign.end,
            style: TextStyle(
              color: context.koraTitleColor,
              fontSize: strong ? 15 : 13,
              fontWeight: strong ? FontWeight.w900 : FontWeight.w800,
            ),
          ),
        ),
        if (onCopy != null)
          IconButton(
            onPressed: onCopy,
            icon: const Icon(Icons.copy_rounded, size: 16),
            visualDensity: VisualDensity.compact,
          ),
      ],
    );
  }
}
