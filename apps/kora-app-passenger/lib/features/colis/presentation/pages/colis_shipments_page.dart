import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:go_router/go_router.dart';

import '../../../../core/di/injector.dart';
import '../../../../core/l10n/app_localization.dart';
import '../../../../core/router/app_router.dart';
import '../../../../core/utils/title_color.dart';
import '../../../auth/presentation/bloc/auth_bloc.dart';
import '../../domain/entities/colis_parcel.dart';
import '../bloc/colis_shipments_cubit.dart';
import '../bloc/colis_tracking_cubit.dart';
import '../widgets/colis_shipment_card.dart';
import '../widgets/colis_step_scaffold.dart';
import '../widgets/colis_surface.dart';
import 'colis_scan_page.dart';
import 'colis_tracking_page.dart';

/// Ce que la liste montre : ce qui roule, ce qui est clos, ce qui attend
/// encore d'être déposé.
///
/// Trois états, trois gestes différents. Un brouillon ne se suit pas, il
/// se finalise ; un colis retiré ne se suit plus, on en garde le reçu.
/// Les mêler ferait chercher un code de retrait sur un dossier qui n'a
/// même pas de référence.
enum _Shelf { active, history, drafts }

/// Écran 10 — « Mes envois & réceptions ».
///
/// Deux axes, et ils ne se recouvrent pas : le **sens** (ce qu'on envoie,
/// ce qu'on attend) et l'**état** (en cours, historique, brouillons). On
/// ne retire pas ce qu'on envoie, et on ne suit pas ce qu'on n'a pas
/// déposé.
class ColisShipmentsPage extends StatelessWidget {
  const ColisShipmentsPage({super.key});

  @override
  Widget build(BuildContext context) => MultiBlocProvider(
    providers: [
      BlocProvider(create: (_) => getIt<ColisShipmentsCubit>()..load()),
      BlocProvider(create: (_) => getIt<ColisTrackingCubit>()),
    ],
    child: const _ShipmentsBody(),
  );
}

class _ShipmentsBody extends StatefulWidget {
  const _ShipmentsBody();

  @override
  State<_ShipmentsBody> createState() => _ColisShipmentsPageState();
}

class _ColisShipmentsPageState extends State<_ShipmentsBody> {
  final _search = TextEditingController();

  var _outgoing = true;
  var _shelf = _Shelf.active;

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }

  /// Le colis part-il du titulaire, ou l'attend-il ?
  ///
  /// **Le contrat ne le dit pas.** `GET parcels` rend aussi bien les
  /// envois que les colis qu'on attend, sans champ pour les
  /// distinguer. On compare donc le nom de l'expéditeur à celui du
  /// compte : c'est un pis-aller, qui se trompera sur deux homonymes,
  /// et il faut que le serveur publie ce sens.
  bool _isOutgoing(ColisParcel parcel) {
    final account = context
        .read<AuthBloc>()
        .state
        .session
        ?.user
        .name
        .trim()
        .toLowerCase();
    final sender = parcel.senderName?.trim().toLowerCase();

    return account == null || sender == null || sender == account;
  }

  /// Un colis est clos une fois remis, retourné ou abandonné : il
  /// quitte « en cours » pour l'historique, où l'on ne cherche plus
  /// qu'un reçu.
  static const _closed = {'withdrawn', 'returned', 'cancelled', 'refused'};

  _Shelf _shelfOf(ColisParcel parcel) {
    if (parcel.isPreregistered) return _Shelf.drafts;
    if (_closed.contains(parcel.status)) return _Shelf.history;

    return _Shelf.active;
  }

  /// Ouvre le suivi, quand le colis en a un.
  Future<void> _follow(ColisParcel parcel) async {
    final reference = parcel.reference;

    if (reference == null) {
      KoraToaster.show(context, context.l10n.colisNoReferenceYet);

      return;
    }

    final found = await context.read<ColisTrackingCubit>().load(reference);

    if (!mounted) return;

    if (found == null) {
      KoraToaster.show(context, context.l10n.colisTrackingUnknown);

      return;
    }

    unawaited(
      context.push(
        AppRouter.colisTrackingPath,
        // L'UUID accompagne le suivi : c'est lui qui donne accès à
        // l'étiquette, au reçu et au lien révocable de ce colis.
        extra: ColisTrackingArgs(tracking: found, parcelUuid: parcel.uuid),
      ),
    );
  }

  /// La recherche porte sur la référence, les deux villes et le
  /// destinataire : c'est par l'un des quatre qu'on se souvient d'un
  /// envoi.
  bool _matches(ColisParcel parcel) {
    final query = _search.text.trim().toLowerCase();
    if (query.isEmpty) return true;

    return [
      ?parcel.reference,
      ?parcel.origin,
      ?parcel.destination,
      ?parcel.recipientName,
    ].any((field) => field.toLowerCase().contains(query));
  }

  List<ColisParcel> _visible(List<ColisParcel> parcels) => [
    for (final parcel in parcels)
      if (_isOutgoing(parcel) == _outgoing &&
          _shelfOf(parcel) == _shelf &&
          _matches(parcel))
        parcel,
  ];

  Future<void> _trackExternal() async {
    await showModalBottomSheet<void>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      // Au-dessus de la coquille d'onglets, sinon le bouton flottant
      // d'assistance recouvre le bas de la feuille.
      useRootNavigator: true,
      backgroundColor: context.koraColors.surface,
      shape: const RoundedRectangleBorder(
        borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
      ),
      builder: (context) => const _TrackExternalSheet(),
    );
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final shipments = context.watch<ColisShipmentsCubit>().state;
    final all = shipments.parcels;

    final outgoing = all.where(_isOutgoing).length;
    final incoming = all.length - outgoing;
    final parcels = _visible(all);

    return Scaffold(
      body: SafeArea(
        bottom: false,
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 18),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              ScreenHeaderless(
                eyebrow: l10n.colisShipmentsEyebrow,
                title: l10n.colisShipmentsTitle,
              ),
              KoraInput(
                hint: l10n.colisShipmentsSearch,
                controller: _search,
                prefixIcon: Icons.search_rounded,
                onChanged: (_) => setState(() {}),
              ),
              const SizedBox(height: AppSpacing.md),
              // Les deux gestes qu'on vient faire ici quand la liste ne
              // contient pas déjà ce qu'on cherche.
              Row(
                children: [
                  // Doré puis discret : déposer est l'action de
                  // l'écran, suivre n'en est que l'alternative. Deux
                  // pavés marine côte à côte, au-dessus d'un onglet
                  // marine lui aussi, ne se départageaient plus.
                  Expanded(
                    child: KoraButton(
                      label: l10n.parcelsCreateTitle,
                      icon: Icons.add_box_outlined,
                      onPressed: () => colisStartShipment(context),
                    ),
                  ),
                  const SizedBox(width: 8),
                  Expanded(
                    child: ColisFlatAction(
                      label: l10n.colisTrackParcel,
                      icon: Icons.travel_explore_rounded,
                      iconTint: AppColors.digital,
                      onTap: _trackExternal,
                    ),
                  ),
                ],
              ),
              const SizedBox(height: AppSpacing.md),
              // Le rail segmenté de la maquette : un seul fond gris
              // porte les deux sens, et celui qu'on regarde se détache
              // en blanc. Deux pavés marine côte à côte se lisaient
              // comme deux boutons, pas comme un choix.
              Container(
                padding: const EdgeInsets.all(4),
                decoration: BoxDecoration(
                  color: context.koraColors.background,
                  borderRadius: BorderRadius.circular(AppRadius.md),
                ),
                child: Row(
                  children: [
                    Expanded(
                      child: _Tab(
                        label: l10n.colisSent(outgoing),
                        icon: Icons.outbox_outlined,
                        selected: _outgoing,
                        onTap: () => setState(() => _outgoing = true),
                      ),
                    ),
                    Expanded(
                      child: _Tab(
                        label: l10n.colisToReceive(incoming),
                        icon: Icons.move_to_inbox_outlined,
                        selected: !_outgoing,
                        onTap: () => setState(() => _outgoing = false),
                      ),
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 10),
              // Les trois états, en pastilles : c'est un filtre, pas un
              // changement d'écran. Elles défilent plutôt que de se
              // partager la largeur — « Pré-enregistrements » ne tient
              // pas dans un tiers d'écran.
              SingleChildScrollView(
                scrollDirection: Axis.horizontal,
                padding: const EdgeInsets.only(bottom: 2),
                child: Row(
                  children: [
                    for (final shelf in _Shelf.values) ...[
                      _ShelfChip(
                        label: _shelfLabel(l10n, shelf),
                        count: _shelfCount(all, shelf),
                        icon: shelf == _Shelf.drafts
                            ? Icons.edit_note_rounded
                            : null,
                        selected: _shelf == shelf,
                        onTap: () => setState(() => _shelf = shelf),
                      ),
                      if (shelf != _Shelf.values.last) const SizedBox(width: 6),
                    ],
                  ],
                ),
              ),
              const SizedBox(height: AppSpacing.md),
              Expanded(
                // Trois états, et non un seul.
                //
                // L'écran affichait « Aucun envoi actif dans cet
                // onglet » dans les trois cas : pendant la lecture,
                // après son échec, et quand le compte n'a vraiment
                // rien. L'accueil montrait quatorze envois au même
                // moment, et celui-ci disait qu'il n'y en avait aucun
                // — un voyageur n'a aucun moyen de savoir lequel des
                // deux écrans dit vrai, ni qu'il peut réessayer.
                child: shipments.isLoading && all.isEmpty
                    ? const _Reading()
                    : shipments.hasFailed && all.isEmpty
                    ? _Unreadable(
                        message:
                            shipments.message ?? l10n.colisShipmentsFailedText,
                        onRetry: () => unawaited(
                          context.read<ColisShipmentsCubit>().load(),
                        ),
                      )
                    : parcels.isEmpty
                    ? _EmptyShelf(
                        onCreate: () => colisStartShipment(context),
                        onTrack: _trackExternal,
                      )
                    : RefreshIndicator(
                        // Un colis change d'état au guichet, pas dans
                        // l'app : le geste de tirer pour relire est
                        // celui qu'on fait en attendant.
                        onRefresh: context.read<ColisShipmentsCubit>().load,
                        child: ListView(
                          padding: const EdgeInsets.only(bottom: AppSpacing.lg),
                          children: [
                            for (final parcel in parcels)
                              ColisShipmentCard(
                                parcel: parcel,
                                onDetails: () => unawaited(_follow(parcel)),
                              ),
                          ],
                        ),
                      ),
              ),
            ],
          ),
        ),
      ),
    );
  }

  String _shelfLabel(AppLocalization l10n, _Shelf shelf) => switch (shelf) {
    _Shelf.active => l10n.colisTabActive,
    _Shelf.history => l10n.colisTabHistory,
    _Shelf.drafts => l10n.colisTabDrafts,
  };

  int _shelfCount(List<ColisParcel> parcels, _Shelf shelf) => parcels
      .where(
        (parcel) =>
            _isOutgoing(parcel) == _outgoing && _shelfOf(parcel) == shelf,
      )
      .length;
}

/// La lecture en cours : l'attente se dit, elle ne se déguise pas en
/// liste vide.
class _Reading extends StatelessWidget {
  const _Reading();

  @override
  Widget build(BuildContext context) => Center(
    child: Column(
      mainAxisSize: MainAxisSize.min,
      children: [
        const SizedBox(
          width: 22,
          height: 22,
          child: CircularProgressIndicator(strokeWidth: 2.4),
        ),
        const SizedBox(height: AppSpacing.sm),
        Text(
          context.l10n.colisShipmentsLoading,
          style: AppTextStyles.caption(context.koraColors.textMuted),
        ),
      ],
    ),
  );
}

/// La lecture a échoué : on le dit, avec la raison du serveur, et on
/// laisse réessayer sur place.
class _Unreadable extends StatelessWidget {
  const _Unreadable({required this.message, required this.onRetry});

  final String message;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;

    return ListView(
      padding: const EdgeInsets.only(bottom: AppSpacing.lg),
      children: [
        ColisNote(
          icon: Icons.cloud_off_outlined,
          title: l10n.colisShipmentsFailedTitle,
          message: message,
        ),
        const SizedBox(height: AppSpacing.md),
        ColisFlatAction(
          label: l10n.colisTrackingRetry,
          icon: Icons.refresh_rounded,
          onTap: onRetry,
        ),
      ],
    );
  }
}

/// Un en-tête sobre : un retour, un surtitre et un titre, sans la marque.
///
/// Les écrans de suivi s'ouvrent par-dessus l'onglet Colis, qui porte
/// déjà le logo : le répéter deux fois de suite n'apporte rien.
class ScreenHeaderless extends StatelessWidget {
  const ScreenHeaderless({super.key, required this.title, this.eyebrow});

  final String title;
  final String? eyebrow;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 10),
      child: Row(
        children: [
          KoraIconButton(
            icon: Icons.arrow_back_rounded,
            onTap: () => context.pop(),
          ),
          const SizedBox(width: 10),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              mainAxisSize: MainAxisSize.min,
              children: [
                if (eyebrow case final eyebrow?) ...[
                  Text(
                    eyebrow.toUpperCase(),
                    style: AppTextStyles.eyebrow(context.koraColors.textMuted),
                  ),
                  const SizedBox(height: 2),
                ],
                Text(
                  title,
                  style: TextStyle(
                    color: context.koraTitleColor,
                    fontSize: 20,
                    fontWeight: FontWeight.w900,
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

/// Un onglet de la liste : envoyés, ou à recevoir.
///
/// Posé dans le rail gris : le retenu passe en blanc avec son ombre,
/// l'autre reste à plat sur le fond. Aucun contour — c'est le rail qui
/// borne les deux.
class _Tab extends StatelessWidget {
  const _Tab({
    required this.label,
    required this.icon,
    required this.selected,
    required this.onTap,
  });

  final String label;
  final IconData icon;
  final bool selected;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final koraColors = context.koraColors;
    final tint = selected ? context.koraTitleColor : koraColors.textMuted;

    return Material(
      color: selected ? koraColors.surface : Colors.transparent,
      borderRadius: BorderRadius.circular(AppRadius.sm),
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(AppRadius.sm),
        child: Container(
          height: 42,
          alignment: Alignment.center,
          padding: const EdgeInsets.symmetric(horizontal: 6),
          decoration: BoxDecoration(
            borderRadius: BorderRadius.circular(AppRadius.sm),
            boxShadow: selected ? kColisCardShadow : null,
          ),
          child: Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              Icon(icon, size: 17, color: tint),
              const SizedBox(width: 6),
              Flexible(
                child: Text(
                  label,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: TextStyle(
                    color: tint,
                    fontSize: 13,
                    fontWeight: selected ? FontWeight.w900 : FontWeight.w600,
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// Le filtre d'état, avec son compte.
///
/// Retenue, elle est marine pleine, avec sa puce dorée et son compte
/// dans un jeton clair ; au repos, elle est blanche à texte atténué. La
/// maquette ne lui donne pas de contour, dans un cas comme dans
/// l'autre : c'est la couleur qui dit lequel est actif.
class _ShelfChip extends StatelessWidget {
  const _ShelfChip({
    required this.label,
    required this.count,
    required this.selected,
    required this.onTap,
    this.icon,
  });

  final String label;
  final int count;
  final bool selected;
  final VoidCallback onTap;

  /// Le pictogramme des brouillons : un dossier non déposé ne se lit pas
  /// comme un état d'acheminement, et la maquette le marque.
  final IconData? icon;

  @override
  Widget build(BuildContext context) {
    final koraColors = context.koraColors;
    final tint = selected ? AppColors.white : koraColors.textMuted;

    return Material(
      color: selected ? AppColors.kora : koraColors.surface,
      borderRadius: BorderRadius.circular(AppRadius.pill),
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(AppRadius.pill),
        child: Container(
          height: 36,
          padding: const EdgeInsets.symmetric(horizontal: 14),
          decoration: BoxDecoration(
            borderRadius: BorderRadius.circular(AppRadius.pill),
            boxShadow: selected ? null : kColisCardShadow,
          ),
          child: Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              if (icon case final icon?) ...[
                Icon(icon, size: 16, color: tint),
                const SizedBox(width: 6),
              ] else if (selected) ...[
                // La puce dorée : elle ne paraît que sur la pastille
                // retenue, comme un voyant allumé.
                Container(
                  width: 7,
                  height: 7,
                  decoration: const BoxDecoration(
                    shape: BoxShape.circle,
                    color: AppColors.gold,
                  ),
                ),
                const SizedBox(width: 7),
              ],
              Text(
                label,
                style: TextStyle(
                  color: tint,
                  fontSize: 13,
                  fontWeight: FontWeight.w800,
                ),
              ),
              const SizedBox(width: 7),
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 1),
                decoration: BoxDecoration(
                  color: selected
                      ? AppColors.white.withValues(alpha: 0.2)
                      : koraColors.background,
                  borderRadius: BorderRadius.circular(AppRadius.pill),
                ),
                child: Text(
                  '$count',
                  style: TextStyle(
                    color: tint,
                    fontSize: 11,
                    fontWeight: FontWeight.w900,
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// Un envoi de la liste : son état, sa référence, son trajet, et ce
/// qu'il reste à faire.
///
/// La maquette construit cette carte en quatre bandes : l'état et la
/// référence, le trajet en trois colonnes, l'avancement dans un encart
class _EmptyShelf extends StatelessWidget {
  const _EmptyShelf({required this.onCreate, required this.onTrack});

  final VoidCallback onCreate;
  final VoidCallback onTrack;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;

    return Center(
      child: SingleChildScrollView(
        child: Container(
          padding: const EdgeInsets.all(AppSpacing.lg),
          decoration: BoxDecoration(
            color: koraColors.surface,
            borderRadius: BorderRadius.circular(AppRadius.md),
            boxShadow: kColisCardShadow,
          ),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              // Le disque gris et sa loupe dorée : la maquette dit en
              // une image qu'on a cherché, pas que l'écran a échoué.
              SizedBox(
                width: 80,
                height: 80,
                child: Stack(
                  children: [
                    Container(
                      width: 80,
                      height: 80,
                      alignment: Alignment.center,
                      decoration: BoxDecoration(
                        color: koraColors.background,
                        shape: BoxShape.circle,
                      ),
                      child: Icon(
                        Icons.inventory_2_outlined,
                        size: 38,
                        color: context.koraTitleColor,
                      ),
                    ),
                    Positioned(
                      top: 0,
                      right: 0,
                      child: Container(
                        width: 26,
                        height: 26,
                        alignment: Alignment.center,
                        decoration: BoxDecoration(
                          color: AppColors.gold.withValues(alpha: 0.3),
                          shape: BoxShape.circle,
                        ),
                        child: Icon(
                          Icons.search_rounded,
                          size: 15,
                          color: context.koraTitleColor,
                        ),
                      ),
                    ),
                  ],
                ),
              ),
              const SizedBox(height: AppSpacing.md),
              Text(
                l10n.colisEmptyTitle,
                textAlign: TextAlign.center,
                style: TextStyle(
                  color: context.koraTitleColor,
                  fontSize: 17,
                  height: 1.25,
                  fontWeight: FontWeight.w900,
                ),
              ),
              const SizedBox(height: 6),
              ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 290),
                child: Text(
                  l10n.colisEmptyText,
                  textAlign: TextAlign.center,
                  style: AppTextStyles.body(koraColors.textMuted),
                ),
              ),
              const SizedBox(height: AppSpacing.md),
              KoraButton(
                label: l10n.parcelsCreateTitle,
                icon: Icons.add_rounded,
                onPressed: onCreate,
              ),
              const SizedBox(height: 8),
              // Le second geste sur fond gris : suivre un colis qu'on
              // n'a pas envoyé reste une alternative, pas l'action de
              // l'écran.
              Material(
                color: koraColors.background,
                borderRadius: BorderRadius.circular(AppRadius.md),
                child: InkWell(
                  onTap: onTrack,
                  borderRadius: BorderRadius.circular(AppRadius.md),
                  child: Container(
                    height: 48,
                    alignment: Alignment.center,
                    child: Row(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Icon(
                          Icons.qr_code_scanner_rounded,
                          size: 18,
                          color: context.koraTitleColor,
                        ),
                        const SizedBox(width: 7),
                        Text(
                          l10n.colisTrackParcel,
                          style: TextStyle(
                            color: context.koraTitleColor,
                            fontSize: 13.5,
                            fontWeight: FontWeight.w800,
                          ),
                        ),
                      ],
                    ),
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// Suivre un colis qu'on n'a pas envoyé, avec le code reçu par message.
class _TrackExternalSheet extends StatefulWidget {
  const _TrackExternalSheet();

  @override
  State<_TrackExternalSheet> createState() => _TrackExternalSheetState();
}

class _TrackExternalSheetState extends State<_TrackExternalSheet> {
  final _reference = TextEditingController();

  @override
  void dispose() {
    _reference.dispose();
    super.dispose();
  }

  /// Scanne l'étiquette, et pose la référence lue dans le champ.
  ///
  /// Elle n'ouvre pas le suivi d'elle-même : la feuille garde son
  /// bouton, et le voyageur voit ce qui a été lu avant de valider. Une
  /// étiquette froissée mal décodée mènerait sinon au colis d'un autre
  /// sans qu'on puisse s'en apercevoir.
  Future<void> _scan() async {
    // Navigateur racine : l'écran de scan se pose **au-dessus** de la
    // coquille d'onglets. Poussé sur le navigateur de la branche, il
    // laissait la barre de navigation et le bouton d'assistance
    // par-dessus la caméra, et c'est la barre qui masquait la consigne
    // de cadrage.
    final reference = await Navigator.of(
      context,
      rootNavigator: true,
    ).push<String>(MaterialPageRoute(builder: (_) => const ColisScanPage()));

    if (!mounted || reference == null) return;

    setState(() => _reference.text = reference);
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;

    return Padding(
      padding: EdgeInsets.fromLTRB(
        18,
        10,
        18,
        18 + MediaQuery.viewInsetsOf(context).bottom,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        mainAxisSize: MainAxisSize.min,
        children: [
          Center(
            child: Container(
              width: 42,
              height: 4,
              decoration: BoxDecoration(
                color: koraColors.line,
                borderRadius: BorderRadius.circular(AppRadius.pill),
              ),
            ),
          ),
          const SizedBox(height: AppSpacing.md),
          Text(
            l10n.colisTrackExternal,
            style: TextStyle(
              color: context.koraTitleColor,
              fontSize: 17,
              fontWeight: FontWeight.w900,
            ),
          ),
          const SizedBox(height: 4),
          Text(
            l10n.colisTrackExternalHint,
            style: AppTextStyles.body(koraColors.textMuted),
          ),
          const SizedBox(height: AppSpacing.md),
          Text(
            l10n.colisReferenceField,
            style: AppTextStyles.caption(koraColors.textMuted),
          ),
          const SizedBox(height: 6),
          KoraInput(
            hint: l10n.parcelsReferenceHint,
            controller: _reference,
            prefixIcon: Icons.search_rounded,
            onChanged: (_) => setState(() {}),
          ),
          const SizedBox(height: AppSpacing.sm),
          // Le QR plutôt que la dictée : une référence a treize
          // caractères et deux tirets, et c'est au guichet, debout, que
          // l'on doit la relire.
          KoraButton(
            label: l10n.colisScanTitle,
            icon: Icons.qr_code_scanner_rounded,
            variant: KoraButtonVariant.secondary,
            onPressed: () => unawaited(_scan()),
          ),
          const SizedBox(height: AppSpacing.md),
          KoraButton(
            label: l10n.colisSearchStatus,
            icon: Icons.arrow_forward_rounded,
            iconPosition: KoraButtonIconPosition.edges,
            // Un code vide ne mène nulle part : le bouton le dit en
            // restant inerte plutôt qu'en ouvrant un écran vide.
            onPressed: _reference.text.trim().isEmpty
                ? null
                : () {
                    final reference = _reference.text.trim();
                    Navigator.of(context).pop();
                    context.push(AppRouter.colisTrackingPath, extra: reference);
                  },
          ),
          const SizedBox(height: AppSpacing.sm),
        ],
      ),
    );
  }
}

/// Les trois étapes d'un envoi, et la barre qui dit où il en est.
///
/// Déposé, en route, prêt au retrait : ce sont les trois moments où le
/// voyageur a quelque chose à faire, ou à ne pas faire. Les cinq jalons
