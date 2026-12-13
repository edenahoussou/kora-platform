import 'package:flutter/material.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../domain/entities/onboard_segment.dart';

/// Choix d'un arrêt — transposé de l'écran « D'où partez-vous ? » de l'app
/// passager (`city_picker_page.dart`), mais pour la vente à bord : ici on
/// ne choisit pas une ville au hasard, on choisit une **montée** ou une
/// **descente** parmi les arrêts que le serveur autorise encore sur ce
/// départ.
///
/// Écran plein, sans bottom nav : une étape de formulaire. Il se referme en
/// renvoyant l'[OnboardStop] choisi :
///
/// ```dart
/// final stop = await Navigator.of(context).push<OnboardStop>(...);
/// ```
///
/// Volontairement dans le monde visuel du **design-system** (mêmes
/// composants que le passager) : ce fichier n'importe donc que le thème
/// partagé, jamais celui de l'app convoyeur, pour éviter la collision des
/// `KoraColors`/`AppColors` homonymes.
class VenteStopPicker extends StatefulWidget {
  const VenteStopPicker({
    required this.eyebrow,
    required this.title,
    required this.stops,
    this.selected,
    super.key,
  });

  /// Surtitre (« Vente à bord »).
  final String eyebrow;

  /// Titre de l'écran (« Où monte le voyageur ? »).
  final String title;

  final List<OnboardStop> stops;
  final OnboardStop? selected;

  @override
  State<VenteStopPicker> createState() => _VenteStopPickerState();
}

class _VenteStopPickerState extends State<VenteStopPicker> {
  String _query = '';

  List<OnboardStop> get _results {
    final String query = _query.trim().toLowerCase();
    if (query.isEmpty) return widget.stops;
    return widget.stops
        .where(
          (OnboardStop stop) =>
              stop.name.toLowerCase().contains(query) ||
              (stop.city ?? '').toLowerCase().contains(query),
        )
        .toList();
  }

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;
    final List<OnboardStop> results = _results;

    return Scaffold(
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 18),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: <Widget>[
              _Header(eyebrow: widget.eyebrow, title: widget.title),
              KoraInput(
                hint: 'Rechercher un arrêt',
                prefixIcon: Icons.search_rounded,
                onChanged: (String value) => setState(() => _query = value),
              ),
              const SizedBox(height: AppSpacing.lg),
              Expanded(
                child: results.isEmpty
                    ? _NoStopFound(query: _query)
                    : ListView(
                        padding: EdgeInsets.zero,
                        children: <Widget>[
                          Text(
                            'ARRÊTS',
                            style: AppTextStyles.eyebrow(koraColors.textMuted),
                          ),
                          const SizedBox(height: 9),
                          _StopList(
                            stops: results,
                            selected: widget.selected,
                            onSelect: (OnboardStop stop) =>
                                Navigator.of(context).pop(stop),
                          ),
                          const SizedBox(height: AppSpacing.xl),
                        ],
                      ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// En-tête : bouton retour, surtitre, titre — reprend la composition de
/// `ScreenHeader` du passager sans dépendre de ce widget (propre à l'app
/// passager).
class _Header extends StatelessWidget {
  const _Header({required this.eyebrow, required this.title});

  final String eyebrow;
  final String title;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return Padding(
      padding: const EdgeInsets.only(top: AppSpacing.md, bottom: 15),
      child: Row(
        children: <Widget>[
          KoraIconButton(
            icon: Icons.chevron_left_rounded,
            onTap: () => Navigator.of(context).pop(),
          ),
          const SizedBox(width: AppSpacing.md),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              mainAxisSize: MainAxisSize.min,
              children: <Widget>[
                Text(
                  eyebrow.toUpperCase(),
                  style: AppTextStyles.eyebrow(koraColors.textMuted),
                ),
                const SizedBox(height: 3),
                Text(title, style: AppTextStyles.heading1(AppColors.kora)),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

/// La liste blanche à coins arrondis, une ligne par arrêt — `.menu-list`
/// du passager.
class _StopList extends StatelessWidget {
  const _StopList({
    required this.stops,
    required this.selected,
    required this.onSelect,
  });

  final List<OnboardStop> stops;
  final OnboardStop? selected;
  final ValueChanged<OnboardStop> onSelect;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return Material(
      color: koraColors.surface,
      borderRadius: BorderRadius.circular(AppRadius.lg),
      clipBehavior: Clip.antiAlias,
      child: Column(
        children: <Widget>[
          for (final OnboardStop stop in stops)
            _StopTile(
              stop: stop,
              isSelected: stop.uuid == selected?.uuid,
              showDivider: stop != stops.last,
              onTap: () => onSelect(stop),
            ),
        ],
      ),
    );
  }
}

class _StopTile extends StatelessWidget {
  const _StopTile({
    required this.stop,
    required this.isSelected,
    required this.showDivider,
    required this.onTap,
  });

  final OnboardStop stop;
  final bool isSelected;
  final bool showDivider;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return InkWell(
      onTap: onTap,
      child: Container(
        constraints: const BoxConstraints(minHeight: 58),
        padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
        decoration: BoxDecoration(
          border: showDivider
              ? Border(bottom: BorderSide(color: koraColors.line))
              : null,
        ),
        child: Row(
          children: <Widget>[
            Container(
              width: 36,
              height: 36,
              alignment: Alignment.center,
              decoration: BoxDecoration(
                color: isSelected ? AppColors.gold : koraColors.background,
                borderRadius: BorderRadius.circular(AppRadius.base),
              ),
              child: Icon(
                isSelected ? Icons.my_location_rounded : Icons.circle_outlined,
                size: 17,
                color: isSelected ? AppColors.kora : AppColors.kora,
              ),
            ),
            const SizedBox(width: AppSpacing.sm + 2),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                mainAxisSize: MainAxisSize.min,
                children: <Widget>[
                  Text(
                    stop.name,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(
                      color: AppColors.kora,
                      fontSize: 12,
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                  if (stop.city != null && stop.city != stop.name) ...<Widget>[
                    const SizedBox(height: 2),
                    Text(
                      stop.city!,
                      style: TextStyle(
                        color: koraColors.textMuted,
                        fontSize: 9,
                      ),
                    ),
                  ],
                ],
              ),
            ),
            Icon(
              Icons.chevron_right_rounded,
              size: 20,
              color: koraColors.textMuted,
            ),
          ],
        ),
      ),
    );
  }
}

class _NoStopFound extends StatelessWidget {
  const _NoStopFound({required this.query});

  final String query;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return Center(
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.xl),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: <Widget>[
            Icon(
              Icons.search_off_rounded,
              size: 34,
              color: koraColors.textMuted,
            ),
            const SizedBox(height: AppSpacing.md),
            Text(
              'Aucun arrêt ne correspond à « $query ».',
              textAlign: TextAlign.center,
              style: AppTextStyles.body(koraColors.textMuted),
            ),
          ],
        ),
      ),
    );
  }
}
