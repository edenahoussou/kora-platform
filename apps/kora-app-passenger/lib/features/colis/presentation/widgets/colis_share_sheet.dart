import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../../../core/l10n/app_localization.dart';
import '../../../../core/utils/title_color.dart';
import '../bloc/colis_share_cubit.dart';
import '../share/colis_tracking_share.dart';

/// Le lien de suivi révocable, et ce qu'on en fait.
///
/// Ce que le lecteur du lien verra est écrit noir sur blanc avant le
/// partage : l'état du colis et son trajet, rien de nominatif. Sans
/// cette phrase, on hésite à envoyer une adresse dont on ne sait pas ce
/// qu'elle montre — ou on l'envoie à tort.
///
/// Le bouton qui coupe le lien est au même endroit que celui qui le
/// copie : c'est le même geste, quelques jours plus tard, et il ne doit
/// pas se chercher.
class ColisShareSheet extends StatelessWidget {
  const ColisShareSheet({
    required this.parcelUuid,
    required this.reference,
    super.key,
  });

  final String parcelUuid;

  /// La référence, nommée dans le message partagé : un lien seul, reçu
  /// sur WhatsApp, ne dit pas de quel colis il parle.
  final String reference;

  /// Ouvre la feuille **au-dessus** du cubit de l'écran appelant : la
  /// feuille a son propre `BuildContext`, et sans ce relais elle ne
  /// trouverait pas le fournisseur.
  static Future<void> open(
    BuildContext context, {
    required ColisShareCubit cubit,
    required String parcelUuid,
    required String reference,
  }) => showModalBottomSheet<void>(
    context: context,
    isScrollControlled: true,
    useSafeArea: true,
    // Au-dessus de la coquille : sans cela, le bouton flottant
    // d'assistance recouvre « Couper le lien de suivi ».
    useRootNavigator: true,
    backgroundColor: context.koraColors.surface,
    shape: const RoundedRectangleBorder(
      borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
    ),
    builder: (_) => BlocProvider.value(
      value: cubit,
      child: ColisShareSheet(parcelUuid: parcelUuid, reference: reference),
    ),
  );

  Future<void> _copy(BuildContext context, String link) async {
    final confirmation = context.l10n.colisLinkCopied;
    await Clipboard.setData(ClipboardData(text: link));
    if (context.mounted) KoraToaster.show(context, confirmation);
  }

  /// La feuille de partage du système — le même geste que le billet
  /// officiel, qui passe son PDF aux applications du téléphone.
  ///
  /// C'est elle qui mène à WhatsApp, et c'est par WhatsApp que le
  /// destinataire reçoit tout le reste.
  Future<void> _send(BuildContext context, String link) async {
    final l10n = context.l10n;
    final sent = await ColisTrackingShare.send(
      message: l10n.colisShareMessage(reference, link),
      subject: l10n.colisShareSubject(reference),
    );

    // Refermée sans rien choisir : rien n'a été envoyé, et l'écran se
    // garde de dire le contraire.
    if (!context.mounted || !sent) return;

    KoraToaster.show(context, l10n.colisShareSent);
  }

  Future<void> _revoke(BuildContext context) async {
    final l10n = context.l10n;
    final cut = await context.read<ColisShareCubit>().revoke(parcelUuid);

    if (!context.mounted || !cut) return;

    KoraToaster.show(context, l10n.colisLinkRevoked);
    Navigator.of(context).pop();
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;
    final state = context.watch<ColisShareCubit>().state;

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
          Text(
            l10n.colisSharePublic,
            style: TextStyle(
              color: context.koraTitleColor,
              fontSize: 17,
              fontWeight: FontWeight.w900,
            ),
          ),
          const SizedBox(height: 6),
          Text(
            l10n.colisSharePublicText,
            style: AppTextStyles.body(koraColors.textMuted),
          ),
          const SizedBox(height: AppSpacing.md),
          if (state.link case final link?) ...[
            Container(
              width: double.infinity,
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(
                color: koraColors.background,
                borderRadius: BorderRadius.circular(AppRadius.md),
              ),
              child: Text(
                link,
                style: TextStyle(
                  color: context.koraTitleColor,
                  fontSize: 12,
                  fontWeight: FontWeight.w700,
                ),
              ),
            ),
            const SizedBox(height: AppSpacing.md),
            KoraButton(
              label: l10n.colisShareNow,
              icon: Icons.ios_share_rounded,
              onPressed: state.isWorking
                  ? null
                  : () => unawaited(_send(context, link)),
            ),
            const SizedBox(height: AppSpacing.sm),
            KoraButton(
              label: l10n.colisCopyLink,
              icon: Icons.copy_rounded,
              variant: KoraButtonVariant.ghost,
              onPressed: () => _copy(context, link),
            ),
            const SizedBox(height: AppSpacing.sm),
            KoraButton(
              label: l10n.colisRevokeLink,
              icon: Icons.link_off_rounded,
              variant: KoraButtonVariant.secondary,
              onPressed: state.isWorking ? null : () => _revoke(context),
            ),
          ] else
            // Pas de lien : soit la demande est en vol, soit elle a
            // échoué. Dans les deux cas le serveur seul peut en émettre
            // un, et l'écran le dit au lieu d'afficher une adresse.
            Text(
              state.hasFailed
                  ? (state.message ?? l10n.colisShareFailed)
                  : l10n.colisShareWorking,
              style: AppTextStyles.body(koraColors.textMuted),
            ),
          if (state.isWorking) ...[
            const SizedBox(height: AppSpacing.md),
            const Center(
              child: SizedBox(
                width: 22,
                height: 22,
                child: CircularProgressIndicator(strokeWidth: 2),
              ),
            ),
          ],
        ],
      ),
    );
  }
}
