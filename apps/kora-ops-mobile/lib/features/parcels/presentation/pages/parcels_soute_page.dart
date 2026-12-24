import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:go_router/go_router.dart';

import '../../../../app/router/app_routes.dart';
import '../../../../core/widgets/app_loading.dart';
import '../../../../core/widgets/app_state_placeholder.dart';
import '../../../../core/widgets/screen_header.dart';
import '../../domain/entities/parcel_manifest.dart';
import '../../domain/entities/parcel_scan_direction.dart';
import '../../domain/entities/parcel_scan_outcome.dart';
import '../cubit/parcels_cubit.dart';
import 'parcels_scan_page.dart';

/// Écran « Colis en soute » du départ géré (MEZ-234) : l'inventaire des
/// colis affectés au départ, présenté comme « Mes ventes ». La carte marine
/// en tête porte le trajet et le bilan (colis, poids, chargés, déchargés) ;
/// une recherche puis un rail d'onglets filtrent la liste par état — à
/// charger, en soute, déchargés — pour rester lisible même avec beaucoup de
/// colis. Le scan se lance depuis chaque colis (bouton « Charger » sur un
/// colis à charger, « Décharger » sur un colis en soute), et un appui sur la
/// carte ouvre le détail complet.
class ParcelsSoutePage extends StatelessWidget {
  const ParcelsSoutePage({super.key});

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: context.koraColors.background,
      appBar: const ScreenHeader(eyebrow: 'Colis', title: 'Colis en soute'),
      body: BlocBuilder<ParcelsCubit, ParcelsState>(
        builder: (BuildContext context, ParcelsState state) {
          if (state.status == ParcelsStatus.noDepart) {
            return const AppStatePlaceholder.empty(
              message: 'Sélectionnez un départ pour voir les colis en soute.',
            );
          }

          // Pas encore de manifeste chargé : plein écran chargement/erreur.
          // Une fois un manifeste connu (y compris cache), on l'affiche et un
          // rechargement se fait par le tirer-pour-rafraîchir.
          if (!state.hasManifest) {
            if (state.status == ParcelsStatus.error) {
              return AppStatePlaceholder.error(
                message:
                    state.errorMessage ??
                    'Impossible de charger les colis du départ.',
                actionLabel: 'Réessayer',
                onAction: () => context.read<ParcelsCubit>().load(),
              );
            }
            return const AppLoading(message: 'Chargement des colis…');
          }

          return RefreshIndicator(
            color: AppColors.gold,
            onRefresh: () => context.read<ParcelsCubit>().load(),
            child: _ManifestView(state: state),
          );
        },
      ),
    );
  }
}

class _ManifestView extends StatefulWidget {
  const _ManifestView({required this.state});

  final ParcelsState state;

  @override
  State<_ManifestView> createState() => _ManifestViewState();
}

class _ManifestViewState extends State<_ManifestView> {
  /// Onglet choisi par le convoyeur. `null` tant qu'il n'a rien touché :
  /// on ouvre alors sur le premier état non vide (voir [_resolveShelf]).
  ParcelLoadState? _shelf;

  /// Recherche par référence de colis (filtre l'onglet affiché).
  String _query = '';

  /// À l'ouverture, se placer sur l'état qui a quelque chose à montrer —
  /// « à charger » au début de la tournée, « en soute » une fois chargé —
  /// plutôt que sur un onglet vide. Le choix du convoyeur, lui, est
  /// conservé à travers les rechargements.
  ParcelLoadState _resolveShelf() {
    final ParcelLoadState? chosen = _shelf;
    if (chosen != null) return chosen;
    if (widget.state.toLoad.isNotEmpty) return ParcelLoadState.toLoad;
    if (widget.state.inHold.isNotEmpty) return ParcelLoadState.inHold;
    if (widget.state.unloaded.isNotEmpty) return ParcelLoadState.unloaded;
    return ParcelLoadState.toLoad;
  }

  List<ManifestParcel> _parcelsFor(ParcelLoadState shelf) {
    switch (shelf) {
      case ParcelLoadState.toLoad:
        return widget.state.toLoad;
      case ParcelLoadState.inHold:
        return widget.state.inHold;
      case ParcelLoadState.unloaded:
        return widget.state.unloaded;
    }
  }

  /// Filtre la liste de l'onglet par la recherche (référence ou arrêts).
  List<ManifestParcel> _filtered(List<ManifestParcel> parcels) {
    final String q = _query.trim().toLowerCase();
    if (q.isEmpty) return parcels;
    return parcels
        .where(
          (ManifestParcel p) =>
              p.reference.toLowerCase().contains(q) ||
              p.displayLoadStop.toLowerCase().contains(q) ||
              p.displayUnloadStop.toLowerCase().contains(q),
        )
        .toList();
  }

  String _emptyLabel(ParcelLoadState shelf) {
    switch (shelf) {
      case ParcelLoadState.toLoad:
        return 'Aucun colis à charger.';
      case ParcelLoadState.inHold:
        return 'Aucun colis en soute.';
      case ParcelLoadState.unloaded:
        return 'Aucun colis déchargé.';
    }
  }

  /// Ouvre l'écran de scan dans le sens demandé, puis recharge le manifeste
  /// au retour (un scan a pu faire avancer un colis). Le convoyeur confirme
  /// lui-même l'arrêt réel sur l'écran de scan — rien n'est recopié ici.
  Future<void> _openScan(ParcelScanDirection direction) async {
    final ParcelsCubit cubit = context.read<ParcelsCubit>();
    final ScaffoldMessengerState messenger = ScaffoldMessenger.of(context);
    final ParcelManifest manifest = widget.state.manifest!;
    final ParcelScanOutcome? outcome = await context.push<ParcelScanOutcome>(
      AppRoutes.colisScan,
      extra: ParcelScanArgs(
        departureUuid: manifest.departure.uuid,
        stops: manifest.stops,
        direction: direction,
      ),
    );
    await cubit.load();
    if (!mounted || outcome == null) return;
    messenger
      ..hideCurrentSnackBar()
      ..showSnackBar(_scanSnackBar(outcome));
  }

  /// Annonce l'issue d'un scan au retour sur « Colis en soute » : vert pour un
  /// chargement/déchargement accepté, ambre pour un enregistrement hors ligne,
  /// bleu pour un doublon.
  SnackBar _scanSnackBar(ParcelScanOutcome outcome) {
    final (Color color, IconData icon) = switch (outcome.kind) {
      ParcelScanOutcomeKind.accepted => (AppColors.success, Icons.check_circle),
      ParcelScanOutcomeKind.pendingSync => (
        AppColors.warning,
        Icons.cloud_off_outlined,
      ),
      ParcelScanOutcomeKind.duplicate => (
        AppColors.digital,
        Icons.info_outline,
      ),
      ParcelScanOutcomeKind.conflict || ParcelScanOutcomeKind.rejected => (
        AppColors.danger,
        Icons.report_problem_outlined,
      ),
    };
    return SnackBar(
      backgroundColor: color,
      behavior: SnackBarBehavior.floating,
      content: Row(
        children: <Widget>[
          Icon(icon, color: AppColors.white, size: 20),
          const SizedBox(width: AppSpacing.sm),
          Expanded(
            child: Text(
              '${outcome.reference} — ${outcome.message}',
              style: const TextStyle(
                color: AppColors.white,
                fontWeight: FontWeight.w600,
              ),
            ),
          ),
        ],
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final ParcelsState state = widget.state;
    final ParcelManifest manifest = state.manifest!;
    final ParcelLoadState shelf = _resolveShelf();
    final List<ManifestParcel> shelfParcels = _parcelsFor(shelf);
    final List<ManifestParcel> parcels = _filtered(shelfParcels);
    final bool searching = _query.trim().isNotEmpty;

    return ListView(
      physics: const AlwaysScrollableScrollPhysics(),
      padding: const EdgeInsets.fromLTRB(
        AppSpacing.md,
        AppSpacing.md,
        AppSpacing.md,
        AppSpacing.xl,
      ),
      children: <Widget>[
        if (state.isFromCache) ...<Widget>[
          const _OfflineBanner(),
          const SizedBox(height: AppSpacing.sm),
        ],
        _DepartureCard(
          departure: manifest.departure,
          summary: manifest.summary,
        ),
        if (state.pendingCount > 0) ...<Widget>[
          const SizedBox(height: AppSpacing.sm),
          _PendingBadge(count: state.pendingCount),
        ],
        const SizedBox(height: AppSpacing.md),
        _SearchField(
          query: _query,
          onChanged: (String value) => setState(() => _query = value),
        ),
        const SizedBox(height: AppSpacing.md),
        _ShelfTabs(
          selected: shelf,
          toLoad: state.toLoad.length,
          inHold: state.inHold.length,
          unloaded: state.unloaded.length,
          onSelect: (ParcelLoadState next) => setState(() => _shelf = next),
        ),
        const SizedBox(height: AppSpacing.md),
        if (parcels.isEmpty && searching)
          _NoMatch(query: _query.trim())
        else if (parcels.isEmpty)
          _ShelfEmpty(label: _emptyLabel(shelf))
        else
          ...parcels.map(
            (ManifestParcel parcel) => Padding(
              padding: const EdgeInsets.only(bottom: AppSpacing.sm),
              child: _ParcelCard(
                parcel: parcel,
                onOpen: () => _showParcelDetail(context, parcel),
                onScan: switch (parcel.loadState) {
                  ParcelLoadState.toLoad => () => _openScan(
                    ParcelScanDirection.load,
                  ),
                  ParcelLoadState.inHold => () => _openScan(
                    ParcelScanDirection.unload,
                  ),
                  ParcelLoadState.unloaded => null,
                },
              ),
            ),
          ),
      ],
    );
  }

  /// Feuille de détails d'un colis : tous les champs du manifeste. La
  /// réponse serveur ne porte volontairement aucun nom, téléphone ni code
  /// de retrait — rien de personnel n'est donc affiché.
  void _showParcelDetail(BuildContext context, ManifestParcel parcel) {
    showModalBottomSheet<void>(
      context: context,
      backgroundColor: Colors.transparent,
      isScrollControlled: true,
      builder: (BuildContext sheetContext) => _ParcelDetailSheet(
        parcel: parcel,
        onScan: switch (parcel.loadState) {
          ParcelLoadState.toLoad => () {
            Navigator.of(sheetContext).pop();
            _openScan(ParcelScanDirection.load);
          },
          ParcelLoadState.inHold => () {
            Navigator.of(sheetContext).pop();
            _openScan(ParcelScanDirection.unload);
          },
          ParcelLoadState.unloaded => null,
        },
      ),
    );
  }
}

class _OfflineBanner extends StatelessWidget {
  const _OfflineBanner();

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(AppSpacing.sm),
      decoration: BoxDecoration(
        color: AppColors.warning.withValues(alpha: 0.12),
        borderRadius: BorderRadius.circular(AppRadius.md),
      ),
      child: Row(
        children: <Widget>[
          const Icon(
            Icons.cloud_off_outlined,
            size: 18,
            color: AppColors.warning,
          ),
          const SizedBox(width: AppSpacing.sm),
          Expanded(
            child: Text(
              'Hors ligne — colis affichés depuis la dernière '
              'synchronisation.',
              style: AppTextStyles.caption(context.koraColors.textPrimary),
            ),
          ),
        ],
      ),
    );
  }
}

/// La carte marine en tête : le trajet, puis le bilan du départ (colis,
/// poids, chargés, déchargés) intégré sous un filet, dans un seul bloc KORA.
class _DepartureCard extends StatelessWidget {
  const _DepartureCard({required this.departure, required this.summary});

  final ParcelManifestDeparture departure;
  final ParcelManifestSummary summary;

  @override
  Widget build(BuildContext context) {
    final String route = <String?>[
      departure.originStop,
      departure.destinationStop,
    ].where((String? s) => s != null && s.isNotEmpty).join(' → ').trim();
    final String when = <String?>[
      departure.departureDate,
      departure.departureTime,
    ].where((String? s) => s != null && s.isNotEmpty).join('  ');

    return KoraCard(
      variant: KoraCardVariant.navy,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: <Widget>[
          Text(
            departure.lineCode,
            style: AppTextStyles.eyebrow(AppColors.gold),
          ),
          const SizedBox(height: 2),
          Text(
            route.isNotEmpty ? route : departure.lineName,
            style: const TextStyle(
              color: AppColors.white,
              fontWeight: FontWeight.w700,
              fontSize: 17,
            ),
          ),
          if (when.isNotEmpty || departure.busRegistration != null) ...<Widget>[
            const SizedBox(height: 6),
            Text(
              <String>[
                if (when.isNotEmpty) when,
                if (departure.busRegistration != null)
                  departure.busRegistration!,
              ].join('  •  '),
              style: TextStyle(
                color: AppColors.white.withValues(alpha: 0.7),
                fontSize: 12,
              ),
            ),
          ],
          Container(
            height: 1,
            margin: const EdgeInsets.symmetric(vertical: AppSpacing.md),
            color: AppColors.white.withValues(alpha: 0.15),
          ),
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: <Widget>[
              _HeaderStat(label: 'Colis', value: '${summary.parcels}'),
              const _HeaderStatDivider(),
              _HeaderStat(
                label: 'Poids',
                value: formatWeight(summary.weightGrams),
              ),
              const _HeaderStatDivider(),
              _HeaderStat(label: 'Chargés', value: '${summary.loaded}'),
              const _HeaderStatDivider(),
              _HeaderStat(label: 'Déchargés', value: '${summary.unloaded}'),
            ],
          ),
        ],
      ),
    );
  }
}

/// Une statistique du bilan, en blanc sur marine.
class _HeaderStat extends StatelessWidget {
  const _HeaderStat({required this.label, required this.value});

  final String label;
  final String value;

  @override
  Widget build(BuildContext context) {
    return Expanded(
      child: Column(
        children: <Widget>[
          Text(
            value,
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: const TextStyle(
              color: AppColors.white,
              fontWeight: FontWeight.w800,
              fontSize: 18,
            ),
          ),
          const SizedBox(height: 3),
          Text(
            label,
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            textAlign: TextAlign.center,
            style: AppTextStyles.eyebrow(
              AppColors.white.withValues(alpha: 0.6),
            ),
          ),
        ],
      ),
    );
  }
}

class _HeaderStatDivider extends StatelessWidget {
  const _HeaderStatDivider();

  @override
  Widget build(BuildContext context) {
    return Container(
      width: 1,
      height: 30,
      color: AppColors.white.withValues(alpha: 0.12),
    );
  }
}

class _PendingBadge extends StatelessWidget {
  const _PendingBadge({required this.count});

  final int count;

  @override
  Widget build(BuildContext context) {
    return Row(
      children: <Widget>[
        const Icon(Icons.sync_rounded, size: 16, color: AppColors.warning),
        const SizedBox(width: AppSpacing.xs),
        Expanded(
          child: Text(
            '$count scan(s) en attente de synchronisation',
            style: AppTextStyles.caption(
              AppColors.warning,
            ).copyWith(fontWeight: FontWeight.w700),
          ),
        ),
      ],
    );
  }
}

/// La recherche de « Colis en soute » (par référence ou arrêt).
class _SearchField extends StatefulWidget {
  const _SearchField({required this.query, required this.onChanged});

  final String query;
  final ValueChanged<String> onChanged;

  @override
  State<_SearchField> createState() => _SearchFieldState();
}

class _SearchFieldState extends State<_SearchField> {
  late final TextEditingController _controller = TextEditingController(
    text: widget.query,
  );

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return KoraInput(
      controller: _controller,
      hint: 'Référence du colis ou arrêt',
      prefixIcon: Icons.search_rounded,
      onChanged: widget.onChanged,
    );
  }
}

/// Le rail d'onglets : trois états, chacun avec son compte, en puces de
/// filtre (comme « Mes ventes »). Déroulant à l'horizontale pour ne jamais
/// tronquer un libellé.
class _ShelfTabs extends StatelessWidget {
  const _ShelfTabs({
    required this.selected,
    required this.toLoad,
    required this.inHold,
    required this.unloaded,
    required this.onSelect,
  });

  final ParcelLoadState selected;
  final int toLoad;
  final int inHold;
  final int unloaded;
  final ValueChanged<ParcelLoadState> onSelect;

  @override
  Widget build(BuildContext context) {
    final List<(ParcelLoadState, String, int)> tabs =
        <(ParcelLoadState, String, int)>[
          (ParcelLoadState.toLoad, 'À charger', toLoad),
          (ParcelLoadState.inHold, 'En soute', inHold),
          (ParcelLoadState.unloaded, 'Déchargés', unloaded),
        ];

    return SingleChildScrollView(
      scrollDirection: Axis.horizontal,
      child: Row(
        children: <Widget>[
          for (final (ParcelLoadState shelf, String label, int count) in tabs)
            Padding(
              padding: const EdgeInsets.only(right: AppSpacing.sm),
              child: KoraFilterChip(
                label: '$label · $count',
                isSelected: shelf == selected,
                showIcon: false,
                onTap: () => onSelect(shelf),
              ),
            ),
        ],
      ),
    );
  }
}

/// L'onglet vide : ce qu'il n'y a pas, sans alarmer.
class _ShelfEmpty extends StatelessWidget {
  const _ShelfEmpty({required this.label});

  final String label;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: AppSpacing.xl),
      child: Column(
        children: <Widget>[
          Icon(
            Icons.inbox_outlined,
            size: 34,
            color: colors.textMuted.withValues(alpha: 0.6),
          ),
          const SizedBox(height: AppSpacing.sm),
          Text(
            label,
            textAlign: TextAlign.center,
            style: AppTextStyles.body(colors.textMuted),
          ),
        ],
      ),
    );
  }
}

/// Aucun colis ne répond à la recherche.
class _NoMatch extends StatelessWidget {
  const _NoMatch({required this.query});

  final String query;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: AppSpacing.xl),
      child: Column(
        children: <Widget>[
          Icon(Icons.search_off_rounded, size: 40, color: colors.textMuted),
          const SizedBox(height: AppSpacing.sm),
          Text(
            'Aucun colis pour « $query »',
            textAlign: TextAlign.center,
            style: AppTextStyles.titleMedium(colors.textPrimary),
          ),
          const SizedBox(height: 4),
          Text(
            'Cherchez la référence d\'un colis (KC-…) ou le nom d\'un arrêt '
            'dans cet onglet.',
            textAlign: TextAlign.center,
            style: AppTextStyles.body(colors.textMuted),
          ),
        ],
      ),
    );
  }
}

/// La carte d'un colis : statut, référence, trajet sur ce départ et poids,
/// puis — selon l'état — le bouton « Charger » ou « Décharger ». Un appui
/// sur la carte ouvre le détail complet.
class _ParcelCard extends StatelessWidget {
  const _ParcelCard({
    required this.parcel,
    required this.onOpen,
    required this.onScan,
  });

  final ManifestParcel parcel;
  final VoidCallback onOpen;

  /// `null` pour un colis déchargé : plus d'action de scan.
  final VoidCallback? onScan;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    final Color accent = _accent(parcel.loadState);
    final DateTime? stamp = parcel.unloadedAt ?? parcel.loadedAt;
    final String? stampLabel = _formatDateTime(stamp);

    return KoraCard(
      onTap: onOpen,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        mainAxisSize: MainAxisSize.min,
        children: <Widget>[
          Row(
            children: <Widget>[
              _loadStateTag(parcel.loadState),
              const Spacer(),
              Flexible(
                child: Text(
                  parcel.reference,
                  overflow: TextOverflow.ellipsis,
                  style: AppTextStyles.caption(colors.textMuted).copyWith(
                    fontWeight: FontWeight.w700,
                    fontFamily: 'monospace',
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: 14),
          _RouteStrip(
            loadStop: parcel.displayLoadStop,
            unloadStop: parcel.displayUnloadStop,
            accent: accent,
          ),
          const SizedBox(height: 12),
          Row(
            children: <Widget>[
              Icon(Icons.scale_outlined, size: 15, color: colors.textMuted),
              const SizedBox(width: AppSpacing.xs),
              Text(
                formatWeight(parcel.weightGrams),
                style: AppTextStyles.caption(colors.textMuted),
              ),
              if (stampLabel != null) ...<Widget>[
                const Spacer(),
                Text(
                  '${parcel.loadState == ParcelLoadState.unloaded ? 'Déchargé' : 'Chargé'} · $stampLabel',
                  style: AppTextStyles.caption(colors.textMuted),
                ),
              ],
            ],
          ),
          if (onScan != null) ...<Widget>[
            const SizedBox(height: AppSpacing.md),
            _ScanButton(loadState: parcel.loadState, onPressed: onScan!),
          ],
        ],
      ),
    );
  }

  static Color _accent(ParcelLoadState loadState) => switch (loadState) {
    ParcelLoadState.toLoad => AppColors.gold,
    ParcelLoadState.inHold => AppColors.digital,
    ParcelLoadState.unloaded => AppColors.success,
  };

  Widget _loadStateTag(ParcelLoadState loadState) => switch (loadState) {
    ParcelLoadState.toLoad => const KoraTag(
      label: 'À charger',
      variant: KoraTagVariant.gold,
    ),
    ParcelLoadState.inHold => const KoraTag(
      label: 'En soute',
      variant: KoraTagVariant.blue,
    ),
    ParcelLoadState.unloaded => const KoraTag(
      label: 'Déchargé',
      variant: KoraTagVariant.success,
    ),
  };
}

/// Le trajet du colis sur ce départ, en deux extrémités reliées par un filet
/// et l'icône du bus — repris de la card passager « Mes envois & réceptions ».
/// L'arrêt de chargement à gauche, celui de déchargement à droite.
class _RouteStrip extends StatelessWidget {
  const _RouteStrip({
    required this.loadStop,
    required this.unloadStop,
    required this.accent,
  });

  final String loadStop;
  final String unloadStop;
  final Color accent;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: <Widget>[
        Expanded(child: _RouteEnd(stop: loadStop, alignEnd: false)),
        const SizedBox(width: AppSpacing.sm),
        Padding(
          padding: const EdgeInsets.only(top: 4),
          child: SizedBox(
            width: 44,
            height: 24,
            child: Stack(
              alignment: Alignment.center,
              children: <Widget>[
                Container(height: 2, color: colors.line),
                Container(
                  width: 24,
                  height: 24,
                  alignment: Alignment.center,
                  decoration: BoxDecoration(
                    shape: BoxShape.circle,
                    color: accent.withValues(alpha: 0.16),
                  ),
                  child: Icon(
                    Icons.directions_bus_rounded,
                    size: 14,
                    color: accent,
                  ),
                ),
              ],
            ),
          ),
        ),
        const SizedBox(width: AppSpacing.sm),
        Expanded(child: _RouteEnd(stop: unloadStop, alignEnd: true)),
      ],
    );
  }
}

/// Un bout du trajet : le nom de l'arrêt, aligné vers l'extérieur de la card.
class _RouteEnd extends StatelessWidget {
  const _RouteEnd({required this.stop, required this.alignEnd});

  final String stop;
  final bool alignEnd;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    return Text(
      stop,
      maxLines: 2,
      overflow: TextOverflow.ellipsis,
      textAlign: alignEnd ? TextAlign.end : TextAlign.start,
      style: TextStyle(
        color: colors.textPrimary,
        fontSize: 15,
        height: 1.2,
        fontWeight: FontWeight.w800,
        letterSpacing: -0.2,
      ),
    );
  }
}

/// Le bouton de scan d'un colis : « Charger » (à charger) ou « Décharger »
/// (en soute). Rien pour un colis déchargé (voir `_ParcelCard.onScan`).
class _ScanButton extends StatelessWidget {
  const _ScanButton({required this.loadState, required this.onPressed});

  final ParcelLoadState loadState;
  final VoidCallback onPressed;

  @override
  Widget build(BuildContext context) {
    switch (loadState) {
      case ParcelLoadState.toLoad:
        return KoraButton(
          label: 'Charger',
          icon: Icons.arrow_upward_rounded,
          onPressed: onPressed,
        );
      case ParcelLoadState.inHold:
        return KoraButton(
          label: 'Décharger',
          icon: Icons.arrow_downward_rounded,
          variant: KoraButtonVariant.secondary,
          onPressed: onPressed,
        );
      case ParcelLoadState.unloaded:
        return const SizedBox.shrink();
    }
  }
}

/// Feuille de détails d'un colis — tous les champs du manifeste, sans donnée
/// personnelle (le serveur n'en renvoie aucune).
class _ParcelDetailSheet extends StatelessWidget {
  const _ParcelDetailSheet({required this.parcel, required this.onScan});

  final ManifestParcel parcel;

  /// `null` pour un colis déchargé : plus d'action de scan.
  final VoidCallback? onScan;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    final String tripRoute = <String?>[
      parcel.originStop,
      parcel.destinationStop,
    ].where((String? s) => s != null && s.isNotEmpty).join(' → ').trim();

    return SafeArea(
      top: false,
      child: Container(
        decoration: BoxDecoration(
          color: colors.background,
          borderRadius: const BorderRadius.vertical(
            top: Radius.circular(AppRadius.xl),
          ),
        ),
        padding: const EdgeInsets.fromLTRB(
          AppSpacing.lg,
          AppSpacing.md,
          AppSpacing.lg,
          AppSpacing.lg,
        ),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: <Widget>[
            Center(
              child: Container(
                width: 40,
                height: 4,
                decoration: BoxDecoration(
                  color: colors.line,
                  borderRadius: BorderRadius.circular(AppRadius.pill),
                ),
              ),
            ),
            const SizedBox(height: AppSpacing.md),
            Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              children: <Widget>[
                _detailTag(parcel.loadState),
                Flexible(
                  child: Text(
                    parcel.reference,
                    overflow: TextOverflow.ellipsis,
                    textAlign: TextAlign.right,
                    style: AppTextStyles.caption(colors.textMuted).copyWith(
                      fontWeight: FontWeight.w700,
                      fontFamily: 'monospace',
                    ),
                  ),
                ),
              ],
            ),
            const SizedBox(height: AppSpacing.md),
            Text(
              '${parcel.displayLoadStop} → ${parcel.displayUnloadStop}',
              style: TextStyle(
                color: colors.textPrimary,
                fontSize: 20,
                fontWeight: FontWeight.w900,
                letterSpacing: -0.4,
              ),
            ),
            const SizedBox(height: AppSpacing.md),
            KoraCard(
              child: Column(
                children: <Widget>[
                  _DetailRow(
                    label: 'Poids',
                    value: formatWeight(parcel.weightGrams),
                  ),
                  _DetailRow(
                    label: 'Chargement (ce départ)',
                    value: parcel.displayLoadStop,
                  ),
                  _DetailRow(
                    label: 'Déchargement (ce départ)',
                    value: parcel.displayUnloadStop,
                  ),
                  if (tripRoute.isNotEmpty)
                    _DetailRow(label: 'Trajet du colis', value: tripRoute),
                  _DetailRow(
                    label: 'Chargé le',
                    value: _formatDateTime(parcel.loadedAt) ?? '—',
                  ),
                  _DetailRow(
                    label: 'Déchargé le',
                    value: _formatDateTime(parcel.unloadedAt) ?? '—',
                    last: true,
                  ),
                ],
              ),
            ),
            if (onScan != null) ...<Widget>[
              const SizedBox(height: AppSpacing.md),
              _ScanButton(loadState: parcel.loadState, onPressed: onScan!),
            ],
          ],
        ),
      ),
    );
  }

  Widget _detailTag(ParcelLoadState loadState) => switch (loadState) {
    ParcelLoadState.toLoad => const KoraTag(
      label: 'À charger',
      variant: KoraTagVariant.gold,
    ),
    ParcelLoadState.inHold => const KoraTag(
      label: 'En soute',
      variant: KoraTagVariant.blue,
    ),
    ParcelLoadState.unloaded => const KoraTag(
      label: 'Déchargé',
      variant: KoraTagVariant.success,
    ),
  };
}

/// Une ligne « libellé … valeur » de la feuille de détails.
class _DetailRow extends StatelessWidget {
  const _DetailRow({
    required this.label,
    required this.value,
    this.last = false,
  });

  final String label;
  final String value;
  final bool last;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    return Padding(
      padding: EdgeInsets.only(bottom: last ? 0 : AppSpacing.sm),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: <Widget>[
          Expanded(
            flex: 5,
            child: Text(label, style: AppTextStyles.caption(colors.textMuted)),
          ),
          const SizedBox(width: AppSpacing.sm),
          Expanded(
            flex: 6,
            child: Text(
              value,
              textAlign: TextAlign.right,
              style: AppTextStyles.body(
                colors.textPrimary,
              ).copyWith(fontWeight: FontWeight.w700),
            ),
          ),
        ],
      ),
    );
  }
}

/// Grammes → libellé lisible (« 3,2 kg », « 450 g »).
String formatWeight(int grams) {
  if (grams < 1000) return '$grams g';
  final double kg = grams / 1000;
  final String text = kg
      .toStringAsFixed(kg.truncateToDouble() == kg ? 0 : 1)
      .replaceAll('.', ',');
  return '$text kg';
}

/// Horodatage serveur → « 22/12/2026 à 09:05 ». `null` si absent.
String? _formatDateTime(DateTime? value) {
  if (value == null) return null;
  final DateTime d = value.toLocal();
  String two(int n) => n.toString().padLeft(2, '0');
  return '${two(d.day)}/${two(d.month)}/${d.year} à ${two(d.hour)}:${two(d.minute)}';
}
