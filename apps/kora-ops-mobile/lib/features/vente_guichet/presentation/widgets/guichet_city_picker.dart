import 'package:flutter/material.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../domain/entities/guichet_catalog.dart';

/// Choix d'une ville — transposé de l'écran « D'où partez-vous ? » de l'app
/// passager (`city_picker_page.dart`), pour la vente guichet. Écran plein,
/// sans bottom nav : une étape de formulaire. Il se referme en renvoyant la
/// [GuichetCity] choisie.
///
/// Monde visuel du **design-system** uniquement (pas le thème convoyeur),
/// pour éviter la collision des `KoraColors`/`AppColors` homonymes.
class GuichetCityPicker extends StatefulWidget {
  const GuichetCityPicker({
    required this.title,
    required this.cities,
    this.eyebrow = 'Vente guichet',
    this.excluded,
    this.selected,
    super.key,
  });

  final String eyebrow;
  final String title;
  final List<GuichetCity> cities;

  /// Ville à retirer de la liste (p.ex. la ville de départ quand on choisit
  /// l'arrivée) : on ne voyage pas d'une ville vers elle-même.
  final GuichetCity? excluded;
  final GuichetCity? selected;

  @override
  State<GuichetCityPicker> createState() => _GuichetCityPickerState();
}

class _GuichetCityPickerState extends State<GuichetCityPicker> {
  String _query = '';

  List<GuichetCity> get _results {
    final String query = _query.trim().toLowerCase();
    return widget.cities.where((GuichetCity city) {
      if (widget.excluded != null && city.uuid == widget.excluded!.uuid) {
        return false;
      }
      if (query.isEmpty) return true;
      return city.name.toLowerCase().contains(query) ||
          (city.region ?? '').toLowerCase().contains(query);
    }).toList();
  }

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;
    final List<GuichetCity> results = _results;

    return Scaffold(
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 18),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: <Widget>[
              _Header(eyebrow: widget.eyebrow, title: widget.title),
              KoraInput(
                hint: 'Rechercher une ville',
                prefixIcon: Icons.search_rounded,
                onChanged: (String value) => setState(() => _query = value),
              ),
              const SizedBox(height: AppSpacing.lg),
              Expanded(
                child: results.isEmpty
                    ? _NoCityFound(query: _query)
                    : ListView(
                        padding: EdgeInsets.zero,
                        children: <Widget>[
                          Text(
                            'VILLES',
                            style: AppTextStyles.eyebrow(koraColors.textMuted),
                          ),
                          const SizedBox(height: 9),
                          _CityList(
                            cities: results,
                            selected: widget.selected,
                            onSelect: (GuichetCity city) =>
                                Navigator.of(context).pop(city),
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
                Text(
                  title,
                  style: AppTextStyles.heading1(koraColors.textPrimary),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _CityList extends StatelessWidget {
  const _CityList({
    required this.cities,
    required this.selected,
    required this.onSelect,
  });

  final List<GuichetCity> cities;
  final GuichetCity? selected;
  final ValueChanged<GuichetCity> onSelect;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return Material(
      color: koraColors.surface,
      borderRadius: BorderRadius.circular(AppRadius.lg),
      clipBehavior: Clip.antiAlias,
      child: Column(
        children: <Widget>[
          for (final GuichetCity city in cities)
            _CityTile(
              city: city,
              isSelected: city.uuid == selected?.uuid,
              showDivider: city != cities.last,
              onTap: () => onSelect(city),
            ),
        ],
      ),
    );
  }
}

class _CityTile extends StatelessWidget {
  const _CityTile({
    required this.city,
    required this.isSelected,
    required this.showDivider,
    required this.onTap,
  });

  final GuichetCity city;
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
                Icons.location_city_rounded,
                size: 17,
                // Sur la pastille dorée (sélectionnée), le bleu nuit ressort ;
                // sinon la pastille suit le thème, donc l'icône aussi — sans
                // quoi elle disparaît sur fond sombre.
                color: isSelected ? AppColors.kora : koraColors.textPrimary,
              ),
            ),
            const SizedBox(width: AppSpacing.sm + 2),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                mainAxisSize: MainAxisSize.min,
                children: <Widget>[
                  Text(
                    city.name,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: TextStyle(
                      color: koraColors.textPrimary,
                      fontSize: 12,
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                  if (city.region != null) ...<Widget>[
                    const SizedBox(height: 2),
                    Text(
                      city.region!,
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

class _NoCityFound extends StatelessWidget {
  const _NoCityFound({required this.query});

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
              'Aucune ville ne correspond à « $query ».',
              textAlign: TextAlign.center,
              style: AppTextStyles.body(koraColors.textMuted),
            ),
          ],
        ),
      ),
    );
  }
}
