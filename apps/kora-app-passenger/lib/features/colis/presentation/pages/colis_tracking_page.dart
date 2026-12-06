import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:go_router/go_router.dart';

import '../../../../core/di/injector.dart';
import '../../../../core/l10n/app_localization.dart';
import '../../../../core/router/app_router.dart';
import '../../../../core/utils/title_color.dart';
import '../../domain/entities/colis_parcel.dart';
import '../../domain/entities/colis_tracking.dart';
import '../bloc/colis_document_cubit.dart';
import '../bloc/colis_parcel_cubit.dart';
import '../bloc/colis_share_cubit.dart';
import '../bloc/colis_tracking_cubit.dart';
import '../widgets/colis_document_sheet.dart';
import '../widgets/colis_server_tracking.dart';
import '../widgets/colis_share_sheet.dart';
import '../widgets/colis_surface.dart';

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

    await ColisDocumentSheet.open(context, document);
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
              const _TrackingHeader(),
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
                          readAt: state.readAt,
                          footer: _Actions(
                            parcelUuid: widget.parcelUuid,
                            parcel: parcel,
                            onLabel: () => unawaited(
                              _openDocument(ColisDocumentCubit.label),
                            ),
                            onReceipt: () => unawaited(
                              _openDocument(ColisDocumentCubit.receipt),
                            ),
                            onShare: () =>
                                unawaited(_share(served.reference)),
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
  });

  final String? parcelUuid;

  /// Le détail du colis, quand le serveur l'a rendu. Il dit si un reçu
  /// existe : avant le paiement, il n'y en a aucun à montrer.
  final ColisParcel? parcel;

  final VoidCallback onLabel;
  final VoidCallback onReceipt;
  final VoidCallback onShare;

  @override
  Widget build(BuildContext context) {
    if (parcelUuid == null) return const SizedBox.shrink();

    final l10n = context.l10n;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (parcel?.recipientName case final recipient?) ...[
          const SizedBox(height: AppSpacing.sm),
          ColisNote(
            icon: Icons.person_outline_rounded,
            title: l10n.colisDesignatedRecipient,
            message: recipient,
          ),
        ],
        const SizedBox(height: AppSpacing.sm),
        KoraButton(
          label: l10n.colisShowLabel,
          icon: Icons.qr_code_2_rounded,
          onPressed: onLabel,
        ),
        // Le reçu naît avec la référence, c'est-à-dire au paiement.
        if (parcel?.reference != null) ...[
          const SizedBox(height: AppSpacing.sm),
          KoraButton(
            label: l10n.colisReceiptTitle,
            icon: Icons.receipt_long_outlined,
            variant: KoraButtonVariant.secondary,
            onPressed: onReceipt,
          ),
        ],
        const SizedBox(height: AppSpacing.sm),
        KoraButton(
          label: l10n.colisShareTracking,
          variant: KoraButtonVariant.secondary,
          icon: Icons.share_outlined,
          onPressed: onShare,
        ),
        const SizedBox(height: AppSpacing.lg),
      ],
    );
  }
}

/// L'en-tête : le retour nommé, et la pastille de session.
///
/// Pas de grand titre : l'écran s'ouvre par-dessus la liste des envois,
/// et c'est son nom qu'on remet sous les yeux pour savoir où l'on
/// retombera en revenant.
class _TrackingHeader extends StatelessWidget {
  const _TrackingHeader();

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;

    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 12),
      child: Row(
        children: [
          InkWell(
            onTap: () => context.pop(),
            borderRadius: BorderRadius.circular(AppRadius.pill),
            child: Padding(
              padding: const EdgeInsets.all(4),
              child: Icon(
                Icons.arrow_back_rounded,
                size: 20,
                color: context.koraTitleColor,
              ),
            ),
          ),
          const SizedBox(width: 8),
          Expanded(
            child: Text(
              l10n.colisShipmentsTitle,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: TextStyle(
                color: context.koraTitleColor,
                fontSize: 15,
                fontWeight: FontWeight.w800,
              ),
            ),
          ),
          // La pastille de session : une puce verte et un mot, posés
          // sur le fond plutôt que dans une carte.
          Container(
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
                  l10n.colisSecureSession,
                  style: TextStyle(
                    color: koraColors.textMuted,
                    fontSize: 11,
                    fontWeight: FontWeight.w700,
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
