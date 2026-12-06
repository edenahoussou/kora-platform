import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../../../core/l10n/app_localization.dart';
import '../../../../core/utils/date_formats.dart';
import '../../../../core/utils/title_color.dart';
import '../../domain/entities/colis_tracking.dart';
import 'colis_surface.dart';

/// Le suivi d'un colis, tel que le serveur le publie — et rien de plus.
///
/// **Cet écran n'affiche que ce qui a une source.** La maquette montrait
/// aussi le numéro du car, le scellé, le dernier poste de contrôle,
/// l'adresse et les heures du guichet : `ParcelPublicTrackingResource`
/// n'en publie aucun, et les inventer ferait venir quelqu'un à une gare
/// sur la foi d'une adresse écrite par l'app. Ces blocs sont donc
/// absents tant que le contrat ne les porte pas.
///
/// Ce qui reste est l'essentiel, et c'est déjà la question qu'on se
/// pose : où en est le colis, quand arrive-t-il, jusqu'à quand peut-on
/// le retirer.
class ColisServerTracking extends StatelessWidget {
  const ColisServerTracking({
    required this.tracking,
    this.readAt,
    this.footer,
    super.key,
  });

  final ColisTracking tracking;

  /// Quand la réponse a été lue, pour dater l'affichage.
  final DateTime? readAt;

  /// Ce que l'écran appelant ajoute sous les jalons — les gestes
  /// réservés au titulaire, par exemple. Posé **dans** la liste et non
  /// dessous : sous une liste défilante, un bloc d'actions resterait
  /// inaccessible sur un petit écran.
  final Widget? footer;

  Future<void> _copy(BuildContext context) async {
    final confirmation = context.l10n.parcelsReferenceCopied;
    await Clipboard.setData(ClipboardData(text: tracking.reference));
    if (context.mounted) KoraToaster.show(context, confirmation);
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final locale = Localizations.localeOf(context).toString();

    return ListView(
      // Un suivi court tient dans l'écran : sans ces physiques, le
      // geste de rafraîchissement de l'écran appelant ne partirait pas.
      physics: const AlwaysScrollableScrollPhysics(),
      padding: const EdgeInsets.only(bottom: AppSpacing.lg),
      children: [
        _Header(
          tracking: tracking,
          readAt: readAt,
          locale: locale,
          onCopy: () => _copy(context),
        ),
        if (tracking.hasIncident) ...[
          const SizedBox(height: AppSpacing.sm),
          ColisNote(
            icon: Icons.report_gmailerrorred_outlined,
            title: l10n.colisState('incident'),
            message: l10n.colisTrackingIncident,
          ),
        ],
        const SizedBox(height: AppSpacing.sm),
        _Facts(tracking: tracking, locale: locale),
        const SizedBox(height: AppSpacing.sm),
        _Timeline(tracking: tracking, locale: locale),
        ?footer,
      ],
    );
  }
}

/// La référence, l'état, et le trajet.
class _Header extends StatelessWidget {
  const _Header({
    required this.tracking,
    required this.readAt,
    required this.locale,
    required this.onCopy,
  });

  final ColisTracking tracking;
  final DateTime? readAt;
  final String locale;
  final VoidCallback onCopy;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;
    final route = [
      tracking.origin,
      tracking.destination,
    ].whereType<String>().join(' → ');

    return Container(
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: koraColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.md),
        boxShadow: kColisCardShadow,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        mainAxisSize: MainAxisSize.min,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  tracking.reference,
                  style: TextStyle(
                    color: context.koraTitleColor,
                    fontSize: 16,
                    fontWeight: FontWeight.w900,
                  ),
                ),
              ),
              IconButton(
                onPressed: onCopy,
                icon: const Icon(Icons.copy_rounded, size: 18),
                tooltip: l10n.parcelsReferenceCopied,
              ),
            ],
          ),
          const SizedBox(height: 4),
          KoraTag(
            label: l10n.colisState(tracking.status),
            variant: tracking.hasIncident
                ? KoraTagVariant.danger
                : KoraTagVariant.success,
          ),
          if (route.isNotEmpty) ...[
            const SizedBox(height: 10),
            Text(
              route,
              style: TextStyle(
                color: koraColors.textMuted,
                fontSize: 13,
                fontWeight: FontWeight.w700,
              ),
            ),
          ],
          if (readAt case final read?) ...[
            const SizedBox(height: 6),
            Text(
              l10n.colisTrackingReadAt(KoraDateFormats.timeIn(read, locale)),
              style: AppTextStyles.caption(koraColors.textMuted),
            ),
          ],
        ],
      ),
    );
  }
}

/// Le poids retenu, l'arrivée estimée et la limite de retrait — les
/// trois seuls chiffres que le contrat publie.
class _Facts extends StatelessWidget {
  const _Facts({required this.tracking, required this.locale});

  final ColisTracking tracking;
  final String locale;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;

    final rows = <(String, String)>[
      if (tracking.weightGrams case final grams?)
        (l10n.colisTrackingWeight, '${(grams / 1000).toStringAsFixed(1)} kg'),
      if (tracking.eta case final eta?)
        (
          l10n.colisTrackingEta,
          '${KoraDateFormats.dayMonthIn(eta, locale)} · '
              '${KoraDateFormats.timeIn(eta, locale)}',
        ),
      if (tracking.withdrawBy case final withdraw?)
        (
          l10n.colisTrackingWithdrawBy,
          KoraDateFormats.dayMonthYearIn(withdraw, locale),
        ),
    ];

    if (rows.isEmpty) return const SizedBox.shrink();

    return Container(
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: koraColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.md),
        boxShadow: kColisCardShadow,
      ),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          for (final (index, row) in rows.indexed) ...[
            if (index > 0) const SizedBox(height: 9),
            Row(
              children: [
                Expanded(
                  child: Text(
                    row.$1,
                    style: TextStyle(
                      color: koraColors.textMuted,
                      fontSize: 13,
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                ),
                Text(
                  row.$2,
                  style: TextStyle(
                    color: context.koraTitleColor,
                    fontSize: 13,
                    fontWeight: FontWeight.w800,
                  ),
                ),
              ],
            ),
          ],
        ],
      ),
    );
  }
}

/// Les jalons observés, du plus ancien au plus récent.
class _Timeline extends StatelessWidget {
  const _Timeline({required this.tracking, required this.locale});

  final ColisTracking tracking;
  final String locale;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;

    return Container(
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: koraColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.md),
        boxShadow: kColisCardShadow,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(
            l10n.colisTrackingTimeline,
            style: TextStyle(
              color: context.koraTitleColor,
              fontSize: 14,
              fontWeight: FontWeight.w900,
            ),
          ),
          const SizedBox(height: AppSpacing.sm),
          if (tracking.timeline.isEmpty)
            Text(
              l10n.colisTrackingNoEvents,
              style: AppTextStyles.caption(koraColors.textMuted),
            ),
          for (final event in tracking.timeline) ...[
            Padding(
              padding: const EdgeInsets.only(bottom: 10),
              child: Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Padding(
                    padding: const EdgeInsets.only(top: 4),
                    child: Icon(
                      Icons.circle,
                      size: 8,
                      color: koraColors.textMuted,
                    ),
                  ),
                  const SizedBox(width: 10),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          l10n.colisState(event.kind),
                          style: TextStyle(
                            color: context.koraTitleColor,
                            fontSize: 13,
                            fontWeight: FontWeight.w800,
                          ),
                        ),
                        Text(
                          [
                            KoraDateFormats.dayMonthIn(
                              event.observedAt,
                              locale,
                            ),
                            KoraDateFormats.timeIn(event.observedAt, locale),
                            ?event.city,
                          ].join(' · '),
                          style: AppTextStyles.caption(koraColors.textMuted),
                        ),
                      ],
                    ),
                  ),
                ],
              ),
            ),
          ],
        ],
      ),
    );
  }
}
