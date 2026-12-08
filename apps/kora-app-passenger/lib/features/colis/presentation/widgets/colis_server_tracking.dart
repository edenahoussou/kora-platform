import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../../../core/l10n/app_localization.dart';
import '../../../../core/utils/date_formats.dart';
import '../../../../core/utils/title_color.dart';
import '../../domain/entities/colis_milestone.dart';
import '../../domain/entities/colis_parcel.dart';
import '../../domain/entities/colis_tracking.dart';
import 'colis_surface.dart';

/// Le suivi d'un colis, tel que le serveur le publie — et rien de plus.
///
/// Deux sources, et elles ne disent pas la même chose. La route publique
/// (`ParcelPublicTrackingResource`) rend l'état, le trajet et les jalons :
/// c'est tout ce qu'un lien partagé doit révéler. Le détail du colis
/// (`ParcelResource`), réservé au titulaire, y ajoute la ligne, le
/// comptoir de retrait, le dernier pointage et le destinataire.
///
/// Chaque carte ne paraît donc que si sa source a répondu. Une maquette
/// montre toujours tout ; un écran qui invente un numéro de car ou une
/// adresse de guichet fait venir quelqu'un pour rien.
class ColisServerTracking extends StatelessWidget {
  const ColisServerTracking({
    required this.tracking,
    this.parcel,
    this.readAt,
    this.onRefresh,
    this.footer,
    super.key,
  });

  final ColisTracking tracking;

  /// Le détail du colis, quand il appartient au compte connecté.
  final ColisParcel? parcel;

  /// Quand la réponse a été lue, pour dater l'affichage.
  final DateTime? readAt;

  /// Relit le suivi. Le geste de traction existe déjà ; ce bouton le
  /// double, car rien ne l'annonce sur un écran qui tient sans défiler.
  final VoidCallback? onRefresh;

  /// Ce que l'écran appelant ajoute sous les cartes — les gestes
  /// réservés au titulaire. Posé **dans** la liste et non dessous :
  /// sous une liste défilante, un bloc d'actions resterait inaccessible
  /// sur un petit écran.
  final Widget? footer;

  /// Les jalons : ceux du détail s'ils sont chargés, sinon ceux du
  /// suivi public. Les deux portent la même forme, mais le détail est
  /// servi par une route non limitée et reste à jour plus longtemps.
  List<ColisTrackingEvent> get _events {
    final owned = parcel?.timeline ?? const [];

    return owned.isNotEmpty ? owned : tracking.timeline;
  }

  Future<void> _copy(BuildContext context) async {
    final confirmation = context.l10n.parcelsReferenceCopied;
    await Clipboard.setData(ClipboardData(text: tracking.reference));
    if (context.mounted) KoraToaster.show(context, confirmation);
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final locale = Localizations.localeOf(context).toString();
    final milestones = ColisMilestones.of(
      status: tracking.status,
      timeline: _events,
    );

    return ListView(
      // Un suivi court tient dans l'écran : sans ces physiques, le
      // geste de rafraîchissement de l'écran appelant ne partirait pas.
      physics: const AlwaysScrollableScrollPhysics(),
      padding: const EdgeInsets.only(bottom: AppSpacing.lg),
      children: [
        _SummaryCard(
          tracking: tracking,
          parcel: parcel,
          readAt: readAt,
          locale: locale,
          onCopy: () => _copy(context),
          onRefresh: onRefresh,
        ),
        if (tracking.hasIncident || parcel?.incidentOpen == true) ...[
          const SizedBox(height: AppSpacing.sm),
          ColisNote(
            icon: Icons.report_gmailerrorred_outlined,
            title: l10n.colisState('incident'),
            message: l10n.colisTrackingIncident,
          ),
        ],
        const SizedBox(height: AppSpacing.sm),
        _MilestonesCard(milestones: milestones, locale: locale),
        if (parcel != null) ...[
          const SizedBox(height: AppSpacing.sm),
          _HandoffCard(parcel: parcel!, tracking: tracking, locale: locale),
        ],
        ?footer,
      ],
    );
  }
}

/// La carte d'en-tête : le numéro officiel, l'état, le trajet, l'heure
/// d'arrivée.
///
/// Navy, comme la carte du billet dans « Mes voyages » : c'est la carte
/// qui porte l'envoi, elle doit se détacher de ce qui l'entoure.
class _SummaryCard extends StatelessWidget {
  const _SummaryCard({
    required this.tracking,
    required this.parcel,
    required this.readAt,
    required this.locale,
    required this.onCopy,
    required this.onRefresh,
  });

  final ColisTracking tracking;
  final ColisParcel? parcel;
  final DateTime? readAt;
  final String locale;
  final VoidCallback onCopy;
  final VoidCallback? onRefresh;

  /// Le blanc atténué des libellés sur fond navy.
  static final Color _muted = AppColors.white.withValues(alpha: 0.65);

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final eta = tracking.eta ?? parcel?.eta;
    final line = parcel?.lineName;

    return KoraCard(
      variant: KoraCardVariant.navy,
      padding: const EdgeInsets.all(AppSpacing.md),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        mainAxisSize: MainAxisSize.min,
        children: [
          // Le libellé et l'état partagent la première ligne ; la
          // référence prend la largeur entière en dessous. Côte à côte,
          // la pastille la rognait — « KC-20261206-70… » ne se dicte
          // pas au guichet, et c'est le seul numéro qui compte ici.
          Row(
            children: [
              Expanded(
                child: Text(
                  l10n.colisOfficialShipmentNo,
                  style: TextStyle(color: _muted, fontSize: 11),
                ),
              ),
              const SizedBox(width: 8),
              // `.navy .tag` : sur une carte navy, une pastille est
              // dorée quel que soit l'état. C'est le texte qui
              // distingue « En transit » de « Retiré », pas la couleur.
              KoraTag(
                label: l10n.colisState(tracking.status),
                variant: KoraTagVariant.gold,
              ),
            ],
          ),
          const SizedBox(height: 2),
          Row(
            children: [
              Flexible(
                child: Text(
                  tracking.reference,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(
                    color: AppColors.white,
                    fontSize: 18,
                    fontWeight: FontWeight.w900,
                    // Une référence se relit chiffre par chiffre quand
                    // on la dicte au guichet.
                    fontFeatures: [FontFeature.tabularFigures()],
                  ),
                ),
              ),
              const SizedBox(width: 6),
              InkWell(
                onTap: onCopy,
                borderRadius: BorderRadius.circular(8),
                child: Padding(
                  padding: const EdgeInsets.all(4),
                  child: Icon(Icons.copy_rounded, size: 16, color: _muted),
                ),
              ),
            ],
          ),
          if (readAt case final read?) ...[
            const SizedBox(height: AppSpacing.sm),
            _SyncRow(
              label: l10n.colisTrackingReadAt(
                KoraDateFormats.timeIn(read, locale),
              ),
              onRefresh: onRefresh,
            ),
          ],
          const SizedBox(height: AppSpacing.md),
          _RouteRow(tracking: tracking, parcel: parcel, line: line),
          if (tracking.weightGrams ?? parcel?.weightGrams
              case final grams?) ...[
            const SizedBox(height: AppSpacing.sm),
            Row(
              children: [
                Expanded(
                  child: Text(
                    l10n.colisTrackingWeight,
                    style: TextStyle(color: _muted, fontSize: 12),
                  ),
                ),
                Text(
                  l10n.colisWeightWithUnit((grams / 1000).toStringAsFixed(1)),
                  style: const TextStyle(
                    color: AppColors.white,
                    fontSize: 13,
                    fontWeight: FontWeight.w800,
                  ),
                ),
              ],
            ),
          ],
          if (eta != null) ...[
            const SizedBox(height: AppSpacing.md),
            _EtaBanner(eta: eta, line: line, locale: locale),
          ],
          if (parcel?.lastSeenCity case final city?) ...[
            const SizedBox(height: AppSpacing.sm),
            Row(
              children: [
                Icon(Icons.place_outlined, size: 14, color: AppColors.gold),
                const SizedBox(width: 6),
                Expanded(
                  child: Text(
                    '${l10n.colisLastCheckpoint} · $city',
                    style: TextStyle(color: _muted, fontSize: 12),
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

/// « Lu à 10:14 », et le bouton qui relit.
class _SyncRow extends StatelessWidget {
  const _SyncRow({required this.label, required this.onRefresh});

  final String label;
  final VoidCallback? onRefresh;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;

    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 7),
      decoration: BoxDecoration(
        color: AppColors.white.withValues(alpha: 0.08),
        borderRadius: BorderRadius.circular(AppRadius.base),
      ),
      child: Row(
        children: [
          Icon(
            Icons.sync_rounded,
            size: 14,
            color: AppColors.white.withValues(alpha: 0.65),
          ),
          const SizedBox(width: 6),
          Expanded(
            child: Text(
              label,
              style: TextStyle(
                color: AppColors.white.withValues(alpha: 0.65),
                fontSize: 12,
              ),
            ),
          ),
          if (onRefresh != null)
            InkWell(
              onTap: onRefresh,
              borderRadius: BorderRadius.circular(6),
              child: Padding(
                padding: const EdgeInsets.symmetric(horizontal: 4, vertical: 2),
                child: Text(
                  l10n.colisRefresh,
                  style: const TextStyle(
                    color: AppColors.gold,
                    fontSize: 12,
                    fontWeight: FontWeight.w800,
                  ),
                ),
              ),
            ),
        ],
      ),
    );
  }
}

/// Départ, ligne, arrivée.
class _RouteRow extends StatelessWidget {
  const _RouteRow({
    required this.tracking,
    required this.parcel,
    required this.line,
  });

  final ColisTracking tracking;
  final ColisParcel? parcel;
  final String? line;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;

    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Expanded(
          child: _Endpoint(
            label: l10n.colisDeparture,
            city: tracking.origin,
            place: parcel?.depositHubLabel,
            alignEnd: false,
          ),
        ),
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: AppSpacing.sm),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              // Le nom de la ligne ne vient que du détail : le suivi
              // public ne le publie pas, et un trait sans nom vaut
              // mieux qu'un numéro de car inventé.
              if (line != null)
                Text(
                  l10n.colisLineTag(line!),
                  style: const TextStyle(
                    color: AppColors.gold,
                    fontSize: 10,
                    fontWeight: FontWeight.w800,
                  ),
                ),
              const SizedBox(height: 4),
              Row(
                children: [
                  const Icon(Icons.circle, size: 7, color: AppColors.gold),
                  Container(
                    width: 26,
                    height: 2,
                    color: AppColors.white.withValues(alpha: 0.35),
                  ),
                  Icon(
                    Icons.directions_bus_rounded,
                    size: 15,
                    color: AppColors.white.withValues(alpha: 0.85),
                  ),
                ],
              ),
            ],
          ),
        ),
        Expanded(
          child: _Endpoint(
            label: l10n.colisArrival,
            city: tracking.destination,
            place: parcel?.destinationHubLabel,
            alignEnd: true,
          ),
        ),
      ],
    );
  }
}

class _Endpoint extends StatelessWidget {
  const _Endpoint({
    required this.label,
    required this.city,
    required this.place,
    required this.alignEnd,
  });

  final String label;
  final String? city;
  final String? place;
  final bool alignEnd;

  @override
  Widget build(BuildContext context) {
    final muted = AppColors.white.withValues(alpha: 0.65);

    return Column(
      crossAxisAlignment: alignEnd
          ? CrossAxisAlignment.end
          : CrossAxisAlignment.start,
      mainAxisSize: MainAxisSize.min,
      children: [
        Text(
          label.toUpperCase(),
          style: TextStyle(
            color: muted,
            fontSize: 10,
            fontWeight: FontWeight.w700,
            letterSpacing: 0.4,
          ),
        ),
        const SizedBox(height: 2),
        Text(
          city ?? '—',
          maxLines: 1,
          overflow: TextOverflow.ellipsis,
          textAlign: alignEnd ? TextAlign.end : TextAlign.start,
          style: const TextStyle(
            color: AppColors.white,
            fontSize: 15,
            fontWeight: FontWeight.w900,
          ),
        ),
        if (place case final name?) ...[
          const SizedBox(height: 2),
          Text(
            name,
            maxLines: 2,
            overflow: TextOverflow.ellipsis,
            textAlign: alignEnd ? TextAlign.end : TextAlign.start,
            style: TextStyle(color: muted, fontSize: 11),
          ),
        ],
      ],
    );
  }
}

/// L'arrivée estimée, et d'où elle sort.
class _EtaBanner extends StatelessWidget {
  const _EtaBanner({
    required this.eta,
    required this.line,
    required this.locale,
  });

  final DateTime eta;
  final String? line;
  final String locale;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;

    return Container(
      padding: const EdgeInsets.all(AppSpacing.sm),
      decoration: BoxDecoration(
        color: AppColors.white.withValues(alpha: 0.08),
        borderRadius: BorderRadius.circular(AppRadius.base),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Icon(Icons.schedule_rounded, size: 18, color: AppColors.gold),
          const SizedBox(width: AppSpacing.sm),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              mainAxisSize: MainAxisSize.min,
              children: [
                Text(
                  '${l10n.colisEtaLabel} · '
                  '${KoraDateFormats.dayMonthIn(eta, locale)} '
                  '${KoraDateFormats.timeIn(eta, locale)}',
                  style: const TextStyle(
                    color: AppColors.white,
                    fontSize: 13,
                    fontWeight: FontWeight.w800,
                  ),
                ),
                const SizedBox(height: 2),
                Text(
                  // Sans nom de ligne, la phrase générique : l'origine
                  // du calcul reste vraie, seul son corridor manque.
                  line == null
                      ? l10n.colisMilestonesSource
                      : l10n.colisEtaSource(line!),
                  style: TextStyle(
                    color: AppColors.white.withValues(alpha: 0.65),
                    fontSize: 11,
                    height: 1.35,
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

/// Les jalons d'acheminement : ceux franchis, celui en cours, ceux qui
/// restent.
///
/// Une frise qui ne montrerait que le passé ne répondrait qu'à la
/// moitié de la question : on veut savoir ce qu'il reste à attendre.
class _MilestonesCard extends StatelessWidget {
  const _MilestonesCard({required this.milestones, required this.locale});

  final List<ColisMilestone> milestones;
  final String locale;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;
    final step = milestones.indexWhere((milestone) => milestone.isActive);
    final done = milestones.where((milestone) => milestone.isDone).length;

    return Container(
      padding: const EdgeInsets.all(AppSpacing.md),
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
                  l10n.colisMilestonesTitle,
                  style: TextStyle(
                    color: context.koraTitleColor,
                    fontSize: 15,
                    fontWeight: FontWeight.w900,
                  ),
                ),
              ),
              Text(
                l10n.colisMilestoneStep(
                  step >= 0 ? step + 1 : done,
                  milestones.length,
                ),
                style: AppTextStyles.caption(koraColors.textMuted),
              ),
            ],
          ),
          const SizedBox(height: AppSpacing.md),
          if (milestones.isEmpty)
            Text(
              l10n.colisTrackingNoEvents,
              style: AppTextStyles.caption(koraColors.textMuted),
            ),
          for (final (index, milestone) in milestones.indexed)
            _MilestoneRow(
              milestone: milestone,
              locale: locale,
              isLast: index == milestones.length - 1,
            ),
          const SizedBox(height: AppSpacing.xs),
          Container(
            padding: const EdgeInsets.all(AppSpacing.sm),
            decoration: colisInsetDecoration(context),
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Icon(
                  Icons.info_outline_rounded,
                  size: 15,
                  color: koraColors.textMuted,
                ),
                const SizedBox(width: AppSpacing.xs),
                Expanded(
                  child: Text(
                    l10n.colisMilestonesSource,
                    style: AppTextStyles.caption(koraColors.textMuted),
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

/// Un jalon : sa pastille, son nom, son heure observée.
class _MilestoneRow extends StatelessWidget {
  const _MilestoneRow({
    required this.milestone,
    required this.locale,
    required this.isLast,
  });

  final ColisMilestone milestone;
  final String locale;
  final bool isLast;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;

    final (background, foreground, icon) = switch (milestone.state) {
      ColisMilestoneState.done => (
        AppColors.success,
        AppColors.white,
        Icons.check_rounded,
      ),
      ColisMilestoneState.active => (
        AppColors.gold,
        AppColors.kora,
        Icons.radio_button_checked_rounded,
      ),
      ColisMilestoneState.upcoming => (
        koraColors.background,
        koraColors.textMuted,
        Icons.schedule_rounded,
      ),
    };

    final observed = milestone.observedAt;
    final detail = [
      if (observed != null) KoraDateFormats.dayMonthIn(observed, locale),
      ?milestone.city,
    ].join(' · ');

    return IntrinsicHeight(
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Column(
            children: [
              Container(
                width: 24,
                height: 24,
                alignment: Alignment.center,
                decoration: BoxDecoration(
                  color: background,
                  shape: BoxShape.circle,
                ),
                child: Icon(icon, size: 14, color: foreground),
              ),
              if (!isLast)
                Expanded(
                  child: Container(
                    width: 2,
                    margin: const EdgeInsets.symmetric(vertical: 2),
                    // Le fil se colore jusqu'où le colis est passé : ce
                    // qui reste à parcourir ne se peint pas comme ce
                    // qui est fait.
                    color: milestone.isDone
                        ? AppColors.success
                        : koraColors.background,
                  ),
                ),
            ],
          ),
          const SizedBox(width: AppSpacing.sm),
          Expanded(
            child: Padding(
              padding: EdgeInsets.only(bottom: isLast ? 0 : AppSpacing.md),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                mainAxisSize: MainAxisSize.min,
                children: [
                  Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Expanded(
                        child: Text(
                          l10n.colisState(milestone.kind),
                          style: TextStyle(
                            color:
                                milestone.state == ColisMilestoneState.upcoming
                                ? koraColors.textMuted
                                : context.koraTitleColor,
                            fontSize: 13,
                            fontWeight: FontWeight.w800,
                          ),
                        ),
                      ),
                      const SizedBox(width: AppSpacing.xs),
                      if (observed != null)
                        Text(
                          KoraDateFormats.timeIn(observed, locale),
                          style: AppTextStyles.caption(koraColors.textMuted),
                        )
                      else if (milestone.isActive)
                        KoraTag(
                          label: l10n.colisActive,
                          variant: KoraTagVariant.blue,
                        )
                      else
                        Text(
                          l10n.colisUpcoming,
                          style: AppTextStyles.caption(koraColors.textMuted),
                        ),
                    ],
                  ),
                  if (detail.isNotEmpty) ...[
                    const SizedBox(height: 2),
                    Text(
                      detail,
                      style: AppTextStyles.caption(koraColors.textMuted),
                    ),
                  ],
                ],
              ),
            ),
          ),
        ],
      ),
    );
  }
}

/// Destinataire et retrait : qui vient chercher le colis, où, et sous
/// quelles conditions.
///
/// Le code secret n'y figure pas, et n'y figurera pas : il part par SMS
/// et WhatsApp vers le seul destinataire. L'afficher ici le rendrait
/// lisible par quiconque emprunte le téléphone de l'expéditeur.
class _HandoffCard extends StatelessWidget {
  const _HandoffCard({
    required this.parcel,
    required this.tracking,
    required this.locale,
  });

  final ColisParcel parcel;
  final ColisTracking tracking;
  final String locale;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;
    final withdrawBy = tracking.withdrawBy ?? parcel.withdrawBy;

    return Container(
      padding: const EdgeInsets.all(AppSpacing.md),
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
              Container(
                width: 32,
                height: 32,
                alignment: Alignment.center,
                decoration: colisInsetDecoration(context),
                child: Icon(
                  Icons.how_to_reg_outlined,
                  size: 18,
                  color: context.koraTitleColor,
                ),
              ),
              const SizedBox(width: AppSpacing.sm),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Text(
                      l10n.colisRecipientSection,
                      style: TextStyle(
                        color: context.koraTitleColor,
                        fontSize: 15,
                        fontWeight: FontWeight.w900,
                      ),
                    ),
                    Text(
                      l10n.colisDeliveryProtocol,
                      style: AppTextStyles.caption(koraColors.textMuted),
                    ),
                  ],
                ),
              ),
            ],
          ),
          if (parcel.recipientName case final recipient?) ...[
            const SizedBox(height: AppSpacing.md),
            Container(
              padding: const EdgeInsets.all(AppSpacing.sm),
              decoration: colisInsetDecoration(context),
              child: Row(
                children: [
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Text(
                          l10n.colisDesignatedRecipient,
                          style: AppTextStyles.caption(koraColors.textMuted),
                        ),
                        const SizedBox(height: 2),
                        Text(
                          recipient,
                          style: TextStyle(
                            color: context.koraTitleColor,
                            fontSize: 14,
                            fontWeight: FontWeight.w800,
                          ),
                        ),
                      ],
                    ),
                  ),
                  // Le téléphone du destinataire n'est pas publié par
                  // le contrat : la pastille dit pourquoi la ligne est
                  // vide, plutôt que de laisser croire à un oubli.
                  KoraTag(
                    label: l10n.colisMasked,
                    variant: KoraTagVariant.neutral,
                  ),
                ],
              ),
            ),
          ],
          if (parcel.destinationHubLabel case final place?) ...[
            const SizedBox(height: AppSpacing.sm),
            Container(
              padding: const EdgeInsets.all(AppSpacing.sm),
              decoration: colisInsetDecoration(context),
              child: Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Icon(
                    Icons.storefront_outlined,
                    size: 18,
                    color: context.koraTitleColor,
                  ),
                  const SizedBox(width: AppSpacing.sm),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Text(
                          l10n.colisPickupPlace,
                          style: AppTextStyles.caption(koraColors.textMuted),
                        ),
                        const SizedBox(height: 2),
                        Text(
                          place,
                          style: TextStyle(
                            color: context.koraTitleColor,
                            fontSize: 14,
                            fontWeight: FontWeight.w800,
                          ),
                        ),
                        if (withdrawBy case final limit?) ...[
                          const SizedBox(height: 2),
                          Text(
                            '${l10n.colisTrackingWithdrawBy} '
                            '${KoraDateFormats.dayMonthYearIn(limit, locale)}',
                            style: AppTextStyles.caption(koraColors.textMuted),
                          ),
                        ],
                      ],
                    ),
                  ),
                ],
              ),
            ),
          ],
          const SizedBox(height: AppSpacing.sm),
          Container(
            padding: const EdgeInsets.all(AppSpacing.sm),
            decoration: colisInsetDecoration(context),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              mainAxisSize: MainAxisSize.min,
              children: [
                Row(
                  children: [
                    Icon(
                      Icons.verified_user_outlined,
                      size: 17,
                      color: context.koraTitleColor,
                    ),
                    const SizedBox(width: AppSpacing.xs),
                    Expanded(
                      child: Text(
                        l10n.colisAntiImpersonation,
                        style: TextStyle(
                          color: context.koraTitleColor,
                          fontSize: 13,
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: AppSpacing.xs),
                Text(
                  l10n.colisAntiImpersonationText,
                  style: AppTextStyles.caption(koraColors.textMuted),
                ),
                const SizedBox(height: AppSpacing.xs),
                Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Icon(
                      Icons.badge_outlined,
                      size: 15,
                      color: AppColors.gold,
                    ),
                    const SizedBox(width: AppSpacing.xs),
                    Expanded(
                      child: Text(
                        l10n.colisIdentityAtCounter,
                        style: TextStyle(
                          color: context.koraTitleColor,
                          fontSize: 11,
                          fontWeight: FontWeight.w700,
                          height: 1.35,
                        ),
                      ),
                    ),
                  ],
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
