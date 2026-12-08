import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:go_router/go_router.dart';

import '../../../../core/di/injector.dart';
import '../../../../core/l10n/app_localization.dart';
import '../../../../core/router/app_router.dart';
import '../../../../core/utils/title_color.dart';
import '../../../../core/widgets/screen_header.dart';
import '../../domain/entities/colis_parcel.dart';
import '../../domain/entities/colis_tracking.dart';
import '../bloc/colis_document_cubit.dart';
import '../bloc/colis_draft_cubit.dart';
import '../bloc/colis_parcel_cubit.dart';
import '../bloc/colis_share_cubit.dart';
import '../bloc/colis_tracking_cubit.dart';
import '../pdf/colis_pdf_actions.dart';
import '../widgets/colis_cancel_action.dart';
import '../widgets/colis_document_sheet.dart';
import '../widgets/colis_server_tracking.dart';
import '../widgets/colis_share_sheet.dart';
import '../widgets/colis_surface.dart';
import 'colis_incident_page.dart';

/// Ce que l'écran de suivi reçoit de l'écran d'où l'on vient.
///
/// Deux cas, et ils ne donnent pas les mêmes droits. Une **référence**
/// seule — le suivi rapide de l'accueil, un lien dicté par un proche —
/// n'ouvre que la route publique : l'état, le trajet, les jalons. L'UUID
/// du colis n'arrive que de la liste des envois du titulaire, et c'est
/// lui qui autorise l'étiquette, le reçu et le lien révocable.
///
/// Sans cette distinction, l'écran proposerait à qui suit le colis d'un
/// autre d'en imprimer l'étiquette.
class ColisTrackingArgs {
  const ColisTrackingArgs({this.reference, this.tracking, this.parcelUuid});

  final String? reference;

  /// Le suivi déjà lu par l'écran appelant, pour ne pas redemander à une
  /// route limitée à quinze appels par minute.
  final ColisTracking? tracking;

  /// L'UUID du colis, quand il appartient au compte connecté.
  final String? parcelUuid;
}

/// Écran 11 — le suivi détaillé d'un envoi.
///
/// Les jalons sont l'objet de l'écran : ils répondent à la seule question
/// que se pose qui attend un colis — où est-il, et quand puis-je y aller.
/// Chacun porte son heure **observée**, pas une estimation déguisée.
///
/// Tout vient du serveur. L'écran lisait auparavant une simulation dès
/// qu'on l'ouvrait sur une simple référence : on y voyait un numéro de
/// car, un scellé et une adresse de guichet qu'aucune route ne publie.
/// Un voyageur s'est déplacé sur la foi de ce genre d'écran une fois de
/// trop ; il n'affiche plus que ce qui a une source.
class ColisTrackingPage extends StatelessWidget {
  const ColisTrackingPage({
    super.key,
    this.reference,
    this.tracking,
    this.parcelUuid,
  });

  /// La référence suivie. `null` quand l'écran s'ouvre sur un suivi déjà
  /// lu, qui porte la sienne.
  final String? reference;

  final ColisTracking? tracking;

  /// Renseigné seulement pour un colis du titulaire.
  final String? parcelUuid;

  @override
  Widget build(BuildContext context) => MultiBlocProvider(
    providers: [
      BlocProvider(create: (_) => getIt<ColisTrackingCubit>()),
      BlocProvider(create: (_) => getIt<ColisParcelCubit>()),
      BlocProvider(create: (_) => getIt<ColisDocumentCubit>()),
      BlocProvider(create: (_) => getIt<ColisShareCubit>()),
    ],
    child: _TrackingBody(
      reference: reference,
      tracking: tracking,
      parcelUuid: parcelUuid,
    ),
  );
}

class _TrackingBody extends StatefulWidget {
  const _TrackingBody({this.reference, this.tracking, this.parcelUuid});

  final String? reference;
  final ColisTracking? tracking;
  final String? parcelUuid;

  @override
  State<_TrackingBody> createState() => _TrackingBodyState();
}

class _TrackingBodyState extends State<_TrackingBody> {
  @override
  void initState() {
    super.initState();

    // Le suivi fourni par l'écran appelant suffit à l'affichage : on ne
    // redemande rien. Sans lui, il faut bien aller le chercher — c'est
    // ce qui manquait, et qui laissait l'écran vide.
    if (widget.tracking == null && widget.reference != null) {
      unawaited(context.read<ColisTrackingCubit>().load(widget.reference!));
    }

    // Le détail du colis porte ce que le suivi public taira toujours :
    // le nom du destinataire, le poids déclaré, le devis. Il n'est
    // lisible que par le titulaire, d'où l'UUID.
    if (widget.parcelUuid case final uuid?) {
      unawaited(context.read<ColisParcelCubit>().load(uuid));
    }
  }

  /// Le suivi affiché : celui du serveur dès qu'il a répondu, sinon
  /// celui que l'écran appelant a transmis.
  ColisTracking? _tracking(ColisTrackingState state) =>
      state.tracking ?? widget.tracking;

  Future<void> _refresh() async {
    final reference = _tracking(
      context.read<ColisTrackingCubit>().state,
    )?.reference;

    await Future.wait([
      if (reference != null) context.read<ColisTrackingCubit>().load(reference),
      if (widget.parcelUuid case final uuid?)
        context.read<ColisParcelCubit>().load(uuid),
    ]);
  }

  /// Ouvre un document du serveur — l'étiquette et son QR, ou le reçu.
  ///
  /// Rien n'est composé localement : le QR de l'étiquette est celui que
  /// le guichet scanne, et le reçu porte le code de certification
  /// fiscale tel que la MECeF l'a rendu.
  Future<void> _openDocument(String kind) async {
    final uuid = widget.parcelUuid;
    if (uuid == null) return;

    final l10n = context.l10n;
    final document = await context.read<ColisDocumentCubit>().load(
      uuid,
      kind: kind,
    );

    if (!mounted) return;

    if (document == null) {
      final message = context.read<ColisDocumentCubit>().state.message;
      KoraToaster.show(context, message ?? l10n.colisDocumentFailed);

      return;
    }

    await ColisDocumentSheet.open(
      context,
      document,
      onDownload: () => _savePdf(uuid, kind),
    );
  }

  /// Enregistre le PDF du serveur là où le voyageur choisit.
  ///
  /// Le reçu ne se lisait qu'à l'écran : la feuille affichait les
  /// montants, et il n'en restait rien une fois refermée. Le serveur
  /// imprime le document — c'est lui qu'on remet, sans le redessiner.
  Future<void> _savePdf(String parcelUuid, String kind) async {
    final l10n = context.l10n;
    final documents = context.read<ColisDocumentCubit>();
    final pdf = await documents.pdf(parcelUuid, kind: kind);

    if (!mounted) return;

    if (pdf == null) {
      KoraToaster.show(
        context,
        documents.state.message ?? l10n.colisDocumentFailed,
      );

      return;
    }

    // `false` quand le sélecteur est refermé sans rien enregistrer :
    // le voyageur a changé d'avis, ce n'est pas un échec à annoncer.
    final saved = await ColisPdfActions.save(pdf);
    if (!mounted || !saved) return;

    KoraToaster.show(
      context,
      kind == ColisDocumentCubit.label
          ? l10n.colisLabelSaved
          : l10n.colisReceiptSaved,
    );
  }

  /// Émet le lien de suivi révocable, puis ouvre la feuille de partage.
  Future<void> _share(String reference) async {
    final uuid = widget.parcelUuid;
    if (uuid == null) return;

    final cubit = context.read<ColisShareCubit>();

    // La feuille s'ouvre d'abord : elle montre l'attente, puis le lien.
    // L'ouvrir après la réponse laisserait l'écran muet le temps de
    // l'aller-retour.
    final sheet = ColisShareSheet.open(
      context,
      cubit: cubit,
      parcelUuid: uuid,
      reference: reference,
    );

    await cubit.link(uuid);
    await sheet;
  }

  /// Abandonne l'envoi, après confirmation, puis quitte l'écran : le
  /// suivi d'un dossier fermé n'a plus rien à montrer.
  Future<void> _cancel() async {
    final uuid = widget.parcelUuid;
    if (uuid == null) return;

    final cancelled = await confirmColisCancel(
      context,
      parcels: context.read<ColisParcelCubit>(),
      parcelUuid: uuid,
    );

    if (!cancelled || !mounted) return;

    context.go('/colis');
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final state = context.watch<ColisTrackingCubit>().state;
    final parcel = context.watch<ColisParcelCubit>().state.parcel;
    final served = _tracking(state);

    return Scaffold(
      body: SafeArea(
        bottom: false,
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 18),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              ScreenHeader(
                eyebrow: l10n.colisShipmentsEyebrow,
                title: l10n.colisTrackingTitle,
                action: const _SessionPill(),
              ),
              Expanded(
                child: served == null
                    ? _Pending(
                        loading: state.isLoading,
                        message: state.message,
                        onRetry: widget.reference == null
                            ? null
                            : () => unawaited(
                                context.read<ColisTrackingCubit>().load(
                                  widget.reference!,
                                ),
                              ),
                      )
                    : RefreshIndicator(
                        onRefresh: _refresh,
                        child: ColisServerTracking(
                          tracking: served,
                          parcel: parcel,
                          readAt: state.readAt,
                          onRefresh: () => unawaited(_refresh()),
                          footer: _Actions(
                            parcelUuid: widget.parcelUuid,
                            parcel: parcel,
                            onLabel: () => unawaited(
                              _openDocument(ColisDocumentCubit.label),
                            ),
                            onReceipt: () => unawaited(
                              _openDocument(ColisDocumentCubit.receipt),
                            ),
                            onShare: () => unawaited(_share(served.reference)),
                            onCancel: () => unawaited(_cancel()),
                            // Le dossier part sur l'UUID : le serveur
                            // n'ouvre un incident que sur un colis du
                            // compte, et refuse (409) celui qui n'a
                            // pas encore de référence logistique.
                            onReport: parcel == null
                                ? null
                                : () => context.push(
                                    AppRouter.colisIncidentPath,
                                    extra: ColisIncidentArgs(
                                      parcelUuid: parcel.uuid,
                                      parcel: parcel,
                                    ),
                                  ),
                          ),
                        ),
                      ),
              ),
              if (served?.status == _available)
                Padding(
                  padding: const EdgeInsets.only(bottom: AppSpacing.lg),
                  child: KoraButton(
                    label: l10n.colisPickupCta,
                    icon: Icons.arrow_forward_rounded,
                    iconPosition: KoraButtonIconPosition.edges,
                    onPressed: () => context.push(
                      AppRouter.colisPickupPath,
                      extra: served!.reference,
                    ),
                  ),
                ),
            ],
          ),
        ),
      ),
    );
  }

  /// Le colis attend son destinataire au guichet d'arrivée.
  static const String _available = 'available';
}

/// L'attente, et l'échec.
///
/// Une référence inconnue et un réseau coupé ne se traitent pas de la
/// même façon : le premier cas n'a rien à réessayer, le second oui. Le
/// message du serveur est repris tel quel — c'est lui qui distingue les
/// deux.
class _Pending extends StatelessWidget {
  const _Pending({required this.loading, this.message, this.onRetry});

  final bool loading;
  final String? message;
  final VoidCallback? onRetry;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;

    return Center(
      child: Column(
        mainAxisAlignment: MainAxisAlignment.center,
        children: [
          if (loading)
            const SizedBox(
              width: 26,
              height: 26,
              child: CircularProgressIndicator(strokeWidth: 2),
            )
          else
            Icon(
              Icons.help_outline_rounded,
              size: 34,
              color: koraColors.textMuted,
            ),
          const SizedBox(height: AppSpacing.md),
          Text(
            loading
                ? l10n.colisTrackingLoading
                : (message ?? l10n.colisTrackingUnknown),
            textAlign: TextAlign.center,
            style: AppTextStyles.body(koraColors.textMuted),
          ),
          if (!loading && onRetry != null) ...[
            const SizedBox(height: AppSpacing.md),
            KoraButton(
              label: l10n.colisTrackingRetry,
              icon: Icons.refresh_rounded,
              variant: KoraButtonVariant.secondary,
              onPressed: onRetry,
            ),
          ],
        ],
      ),
    );
  }
}

/// Ce que le titulaire peut faire de son colis.
///
/// **Rien de tout ceci pour qui suit par référence.** L'étiquette, le
/// reçu et le lien révocable supposent que le colis appartient au compte
/// connecté : le serveur refuserait, et proposer ces gestes à un tiers
/// laisserait croire qu'il a des droits sur l'envoi.
class _Actions extends StatelessWidget {
  const _Actions({
    required this.parcelUuid,
    required this.parcel,
    required this.onLabel,
    required this.onReceipt,
    required this.onShare,
    required this.onCancel,
    required this.onReport,
  });

  final String? parcelUuid;

  /// Le détail du colis, quand le serveur l'a rendu. Il dit si un reçu
  /// existe : avant le paiement, il n'y en a aucun à montrer.
  final ColisParcel? parcel;

  final VoidCallback onLabel;
  final VoidCallback onReceipt;
  final VoidCallback onShare;

  /// Abandonne l'envoi. N'est offert que tant que le serveur
  /// l'accepte — c'est-à-dire avant l'encaissement.
  final VoidCallback onCancel;

  /// Ouvre le signalement d'incident, dossier en main. Nul tant que le
  /// détail du colis n'a pas été lu : sans lui, rien à signaler.
  final VoidCallback? onReport;

  /// Reprend le règlement d'un colis pesé mais pas encore réglé.
  ///
  /// Le devis se lisait au sortir du guichet, et nulle part ailleurs :
  /// qui fermait l'app à ce moment-là ne pouvait plus payer son colis
  /// depuis le téléphone — le brouillon, lui, ne survit pas. Le dossier
  /// du serveur suffit à le reconstruire, et c'est lui qu'on reprend.
  void _resume(BuildContext context, ColisParcel parcel) {
    getIt<ColisDraftCubit>().resume(parcel);
    unawaited(context.push(AppRouter.colisQuotePath));
  }

  @override
  Widget build(BuildContext context) {
    if (parcelUuid == null) return const SizedBox.shrink();

    final l10n = context.l10n;
    final held = parcel;

    final owes = held != null && held.isWeighed && held.quote != null;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        const SizedBox(height: AppSpacing.sm),
        // Un seul bloc, comme le détail d'un billet : quatre boutons
        // pleine largeur empilés pesaient tous le même poids et
        // repoussaient l'assistance hors de l'écran. En liste, on lit
        // d'un coup ce que le dossier permet, et chaque ligne dit ce
        // qu'elle fait.
        KoraMenuList(
          items: [
            // Pesé, chiffré, pas encore réglé : c'est la seule chose à
            // faire sur cet écran, et elle passe donc en tête.
            if (owes)
              KoraMenuItem(
                icon: Icons.lock_outline_rounded,
                title: l10n.colisResumePayment,
                subtitle: l10n.colisActionPayHint,
                onTap: () => _resume(context, held),
              ),
            KoraMenuItem(
              icon: Icons.qr_code_2_rounded,
              title: l10n.colisShowLabel,
              subtitle: l10n.colisActionLabelHint,
              onTap: onLabel,
            ),
            // Le reçu naît avec la référence, c'est-à-dire au paiement.
            if (parcel?.reference != null)
              KoraMenuItem(
                icon: Icons.receipt_long_outlined,
                title: l10n.colisReceiptTitle,
                subtitle: l10n.colisActionReceiptHint,
                onTap: onReceipt,
              ),
            KoraMenuItem(
              icon: Icons.share_outlined,
              title: l10n.colisShareTracking,
              subtitle: l10n.colisActionShareHint,
              onTap: onShare,
            ),
            // Dernier de la liste, et seulement tant qu'il aboutit :
            // le serveur ferme la porte dès l'encaissement.
            if (held?.canCancel == true)
              KoraMenuItem(
                icon: Icons.cancel_outlined,
                title: l10n.colisCancelAction,
                subtitle: l10n.colisCancelHint,
                onTap: onCancel,
              ),
          ],
        ),
        const SizedBox(height: AppSpacing.sm),
        // Le signalement veut une référence logistique : avant le
        // paiement, la cellule litiges n'a pas de dossier à ouvrir.
        if (onReport case final report? when held?.canReportIncident == true)
          _SupportCard(line: held?.lineName, onReport: report),
        const SizedBox(height: AppSpacing.lg),
      ],
    );
  }
}

/// L'assistance de la ligne, et la porte du litige.
///
/// Un colis qui n'avance plus se signale depuis l'écran où on l'a
/// constaté : renvoyer vers un menu d'aide générique obligeait à
/// redonner la référence qu'on avait sous les yeux.
class _SupportCard extends StatelessWidget {
  const _SupportCard({required this.line, required this.onReport});

  /// La ligne qui porte le colis, quand le serveur la nomme.
  final String? line;

  final VoidCallback onReport;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;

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
          Text(
            line == null
                ? l10n.colisClaimsSupport
                : l10n.colisLineSupport(line!),
            style: TextStyle(
              color: context.koraTitleColor,
              fontSize: 14,
              fontWeight: FontWeight.w900,
            ),
          ),
          const SizedBox(height: 2),
          Text(
            l10n.colisConvoyDesk,
            style: AppTextStyles.caption(koraColors.textMuted),
          ),
          const SizedBox(height: AppSpacing.sm),
          Align(
            alignment: Alignment.centerLeft,
            child: InkWell(
              onTap: onReport,
              borderRadius: BorderRadius.circular(AppRadius.base),
              child: Padding(
                padding: const EdgeInsets.symmetric(vertical: 6),
                child: Row(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    const Icon(
                      Icons.report_problem_outlined,
                      size: 17,
                      color: AppColors.danger,
                    ),
                    const SizedBox(width: AppSpacing.xs),
                    Flexible(
                      child: Text(
                        l10n.colisReportIncident,
                        style: const TextStyle(
                          color: AppColors.danger,
                          fontSize: 13,
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                    ),
                  ],
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }
}

/// La pastille de session, posée à droite de l'en-tête.
///
/// Elle dit que la lecture se fait sur une session authentifiée — ce
/// qui explique pourquoi cet écran montre le destinataire et le reçu là
/// où un lien partagé ne montre que l'acheminement.
class _SessionPill extends StatelessWidget {
  const _SessionPill();

  @override
  Widget build(BuildContext context) {
    final koraColors = context.koraColors;

    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
      decoration: BoxDecoration(
        color: koraColors.background,
        borderRadius: BorderRadius.circular(AppRadius.pill),
      ),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Container(
            width: 6,
            height: 6,
            decoration: const BoxDecoration(
              shape: BoxShape.circle,
              color: AppColors.success,
            ),
          ),
          const SizedBox(width: 6),
          Text(
            context.l10n.colisSecureSession,
            style: TextStyle(
              color: koraColors.textMuted,
              fontSize: 11,
              fontWeight: FontWeight.w700,
            ),
          ),
        ],
      ),
    );
  }
}
