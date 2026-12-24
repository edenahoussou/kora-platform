import 'package:flutter/material.dart';

import '../../../../app/theme/app_colors.dart';
import '../../../../app/theme/app_radius.dart';
import '../../../../app/theme/app_spacing.dart';
import '../../../../app/theme/app_text_styles.dart';
import '../../../../app/theme/kora_colors.dart';
import '../../../../core/widgets/screen_header.dart';
import '../../domain/entities/parcel_manifest.dart';

/// Sélecteur d'arrêt plein écran, repris de l'écran passager « D'où
/// partez-vous ? » : un en-tête, une recherche, puis la liste des arrêts du
/// départ. Le convoyeur touche un arrêt, l'écran se referme en le renvoyant
/// ([ParcelStop]) à l'appelant — le choix s'affiche alors dans le champ de
/// l'écran de scan.
///
/// Il ne liste **que** les arrêts qu'on lui passe : au déchargement, l'écran
/// de scan lui retire l'arrêt de départ (on ne décharge jamais là où l'on a
/// chargé).
class ParcelStopPickerPage extends StatefulWidget {
  const ParcelStopPickerPage({
    required this.stops,
    this.selectedUuid,
    this.title = 'Arrêt où se trouve le bus',
    super.key,
  });

  final List<ParcelStop> stops;
  final String? selectedUuid;
  final String title;

  @override
  State<ParcelStopPickerPage> createState() => _ParcelStopPickerPageState();
}

class _ParcelStopPickerPageState extends State<ParcelStopPickerPage> {
  String _query = '';

  /// Libellé complet d'un arrêt (nom, et la ville quand elle précise le nom)
  /// — c'est sur lui que porte la recherche.
  String _label(ParcelStop stop) => stop.city != null && stop.city != stop.name
      ? '${stop.name} · ${stop.city}'
      : stop.name;

  List<ParcelStop> get _results {
    final String q = _query.trim().toLowerCase();
    if (q.isEmpty) return widget.stops;
    return widget.stops
        .where((ParcelStop s) => _label(s).toLowerCase().contains(q))
        .toList();
  }

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    final List<ParcelStop> results = _results;

    return Scaffold(
      backgroundColor: colors.background,
      appBar: ScreenHeader(
        eyebrow: 'Scanner un colis',
        title: widget.title,
        onBack: () => Navigator.of(context).maybePop(),
      ),
      body: Padding(
        padding: const EdgeInsets.symmetric(horizontal: AppSpacing.md),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: <Widget>[
            _SearchField(
              onChanged: (String value) => setState(() => _query = value),
            ),
            const SizedBox(height: AppSpacing.lg),
            Expanded(
              child: results.isEmpty
                  ? _NoStopFound(query: _query.trim())
                  : ListView(
                      padding: EdgeInsets.zero,
                      children: <Widget>[
                        Text(
                          'Arrêts du départ',
                          style: AppTextStyles.eyebrow(colors.textMuted),
                        ),
                        const SizedBox(height: AppSpacing.sm),
                        Material(
                          color: colors.surface,
                          borderRadius: BorderRadius.circular(AppRadius.lg),
                          clipBehavior: Clip.antiAlias,
                          child: Column(
                            children: <Widget>[
                              for (final ParcelStop stop in results)
                                _StopTile(
                                  stop: stop,
                                  isSelected: stop.uuid == widget.selectedUuid,
                                  showDivider: stop != results.last,
                                  onTap: () => Navigator.of(context).pop(stop),
                                ),
                            ],
                          ),
                        ),
                        const SizedBox(height: AppSpacing.xl),
                      ],
                    ),
            ),
          ],
        ),
      ),
    );
  }
}

/// Champ de recherche d'arrêt, loupe en tête.
class _SearchField extends StatelessWidget {
  const _SearchField({required this.onChanged});

  final ValueChanged<String> onChanged;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    return TextField(
      onChanged: onChanged,
      style: AppTextStyles.body(colors.textPrimary),
      decoration: InputDecoration(
        hintText: 'Rechercher un arrêt',
        hintStyle: AppTextStyles.body(colors.textMuted),
        prefixIcon: Icon(Icons.search_rounded, color: colors.textMuted),
        filled: true,
        fillColor: colors.surface,
        contentPadding: const EdgeInsets.symmetric(
          horizontal: AppSpacing.md,
          vertical: AppSpacing.sm,
        ),
        enabledBorder: OutlineInputBorder(
          borderRadius: BorderRadius.circular(AppRadius.md),
          borderSide: BorderSide(color: colors.line),
        ),
        focusedBorder: OutlineInputBorder(
          borderRadius: BorderRadius.circular(AppRadius.md),
          borderSide: const BorderSide(color: AppColors.digital, width: 2),
        ),
        border: OutlineInputBorder(
          borderRadius: BorderRadius.circular(AppRadius.md),
          borderSide: BorderSide(color: colors.line),
        ),
      ),
    );
  }
}

/// Une ligne d'arrêt : pastille, nom, ville, chevron. L'arrêt déjà choisi
/// prend le doré.
class _StopTile extends StatelessWidget {
  const _StopTile({
    required this.stop,
    required this.isSelected,
    required this.showDivider,
    required this.onTap,
  });

  final ParcelStop stop;
  final bool isSelected;
  final bool showDivider;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    final bool hasCity = stop.city != null && stop.city != stop.name;

    return InkWell(
      onTap: onTap,
      child: Container(
        constraints: const BoxConstraints(minHeight: 58),
        padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
        decoration: BoxDecoration(
          border: showDivider
              ? Border(bottom: BorderSide(color: colors.line))
              : null,
        ),
        child: Row(
          children: <Widget>[
            Container(
              width: 36,
              height: 36,
              alignment: Alignment.center,
              decoration: BoxDecoration(
                color: isSelected ? AppColors.gold : colors.background,
                borderRadius: BorderRadius.circular(AppRadius.sm),
              ),
              child: Icon(
                isSelected ? Icons.my_location_rounded : Icons.place_outlined,
                size: 18,
                color: isSelected ? AppColors.kora : colors.textPrimary,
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
                    style: TextStyle(
                      color: colors.textPrimary,
                      fontSize: 14,
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                  if (hasCity) ...<Widget>[
                    const SizedBox(height: 2),
                    Text(
                      stop.city!,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: AppTextStyles.caption(colors.textMuted),
                    ),
                  ],
                ],
              ),
            ),
            Icon(
              Icons.chevron_right_rounded,
              size: 20,
              color: colors.textMuted,
            ),
          ],
        ),
      ),
    );
  }
}

/// Aucun arrêt ne correspond à la recherche.
class _NoStopFound extends StatelessWidget {
  const _NoStopFound({required this.query});

  final String query;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.xl),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: <Widget>[
            Icon(Icons.search_off_rounded, size: 34, color: colors.textMuted),
            const SizedBox(height: AppSpacing.md),
            Text(
              query.isEmpty
                  ? 'Aucun arrêt disponible.'
                  : 'Aucun arrêt pour « $query ».',
              textAlign: TextAlign.center,
              style: AppTextStyles.body(colors.textMuted),
            ),
          ],
        ),
      ),
    );
  }
}
