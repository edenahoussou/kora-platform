import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:go_router/go_router.dart';

import '../../../../app/theme/app_colors.dart';
import '../../../../app/theme/app_radius.dart';
import '../../../../app/theme/app_spacing.dart';
import '../../../../app/theme/app_text_styles.dart';
import '../../../../app/theme/kora_colors.dart';
import '../../../../core/widgets/kora_button.dart';
import '../../../../core/widgets/screen_header.dart';
import '../../domain/entities/parcel_manifest.dart';
import '../../domain/entities/parcel_scan_direction.dart';
import '../../domain/entities/parcel_scan_outcome.dart';
import '../cubit/scan_parcel_cubit.dart';
import 'parcel_stop_picker_page.dart';

/// Arguments de l'écran de scan colis : le départ, ses arrêts (pour que le
/// convoyeur confirme l'arrêt réel) et le sens initial choisi depuis l'écran
/// « Colis en soute ».
class ParcelScanArgs {
  const ParcelScanArgs({
    required this.departureUuid,
    required this.stops,
    required this.direction,
  });

  final String departureUuid;
  final List<ParcelStop> stops;
  final ParcelScanDirection direction;
}

/// Scan d'un colis au chargement ou au déchargement (MEZ-234). Le convoyeur
/// choisit le sens, confirme l'arrêt **où se trouve réellement le bus** (jamais
/// recopié en silence), puis scanne le bordereau.
class ParcelsScanPage extends StatefulWidget {
  const ParcelsScanPage({required this.args, super.key});

  final ParcelScanArgs args;

  @override
  State<ParcelsScanPage> createState() => _ParcelsScanPageState();
}

class _ParcelsScanPageState extends State<ParcelsScanPage> {
  late ParcelScanDirection _direction = widget.args.direction;
  String? _stopUuid;

  /// Les arrêts proposés selon le sens. Au **déchargement**, on retire
  /// l'arrêt de départ (séquence la plus basse) : on ne décharge jamais là
  /// où le colis a été chargé — p. ex. Cotonou ne doit pas apparaître.
  List<ParcelStop> get _visibleStops {
    final List<ParcelStop> stops = widget.args.stops;
    if (_direction != ParcelScanDirection.unload || stops.isEmpty) {
      return stops;
    }
    final int originSequence = stops
        .map((ParcelStop s) => s.sequence)
        .reduce((int a, int b) => a < b ? a : b);
    return stops.where((ParcelStop s) => s.sequence != originSequence).toList();
  }

  /// L'arrêt choisi, résolu depuis son identifiant (ou `null`).
  ParcelStop? get _selectedStop {
    for (final ParcelStop s in widget.args.stops) {
      if (s.uuid == _stopUuid) return s;
    }
    return null;
  }

  /// Change le sens et invalide l'arrêt choisi s'il n'est plus proposé
  /// (ex. l'arrêt de départ sélectionné puis passage au déchargement).
  void _changeDirection(ParcelScanDirection direction) {
    setState(() {
      _direction = direction;
      final bool stillVisible = _visibleStops.any(
        (ParcelStop s) => s.uuid == _stopUuid,
      );
      if (!stillVisible) _stopUuid = null;
    });
  }

  Future<void> _pickStop() async {
    final ParcelStop? chosen = await Navigator.of(context).push<ParcelStop>(
      MaterialPageRoute<ParcelStop>(
        builder: (BuildContext _) => ParcelStopPickerPage(
          stops: _visibleStops,
          selectedUuid: _stopUuid,
          title: _direction == ParcelScanDirection.unload
              ? 'Arrêt de déchargement'
              : 'Arrêt où se trouve le bus',
        ),
      ),
    );
    if (chosen != null && mounted) {
      setState(() => _stopUuid = chosen.uuid);
    }
  }

  /// Après un scan conclusif (accepté, à synchroniser ou doublon), on ramène
  /// le convoyeur sur « Colis en soute » en lui renvoyant l'issue — qui y est
  /// annoncée. Les refus (mauvais arrêt, lecture impossible…) restent à
  /// l'écran pour qu'il corrige et rescanne.
  void _onScanState(BuildContext context, ScanParcelState state) {
    if (state.status != ScanParcelStatus.result) return;
    final ParcelScanOutcome? outcome = state.outcome;
    if (outcome == null) return;
    final bool conclusive = switch (outcome.kind) {
      ParcelScanOutcomeKind.accepted ||
      ParcelScanOutcomeKind.pendingSync ||
      ParcelScanOutcomeKind.duplicate => true,
      ParcelScanOutcomeKind.conflict || ParcelScanOutcomeKind.rejected => false,
    };
    if (conclusive && context.canPop()) {
      context.pop(outcome);
    }
  }

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;
    return Scaffold(
      backgroundColor: koraColors.background,
      appBar: const ScreenHeader(eyebrow: 'Colis', title: 'Scanner un colis'),
      body: BlocConsumer<ScanParcelCubit, ScanParcelState>(
        listener: _onScanState,
        builder: (BuildContext context, ScanParcelState state) {
          return ListView(
            padding: const EdgeInsets.all(AppSpacing.md),
            children: <Widget>[
              const _SectionLabel('Sens du scan'),
              const SizedBox(height: AppSpacing.sm),
              _DirectionToggle(
                direction: _direction,
                onChanged: state.isScanning ? null : _changeDirection,
              ),
              const SizedBox(height: AppSpacing.lg),
              _SectionLabel(
                _direction == ParcelScanDirection.unload
                    ? 'Arrêt de déchargement'
                    : 'Arrêt où se trouve le bus',
              ),
              const SizedBox(height: AppSpacing.sm),
              _StopField(
                stop: _selectedStop,
                onTap: state.isScanning ? null : _pickStop,
              ),
              const SizedBox(height: AppSpacing.xl),
              KoraButton(
                label: _direction == ParcelScanDirection.load
                    ? 'Scanner au chargement'
                    : 'Scanner au déchargement',
                icon: Icons.qr_code_scanner_rounded,
                isLoading: state.isScanning,
                onPressed: _stopUuid == null || state.isScanning
                    ? null
                    : () => context.read<ScanParcelCubit>().scan(
                        departureUuid: widget.args.departureUuid,
                        stopUuid: _stopUuid!,
                        direction: _direction,
                      ),
              ),
              if (_stopUuid == null) ...<Widget>[
                const SizedBox(height: AppSpacing.sm),
                Text(
                  'Choisissez d\'abord l\'arrêt où vous êtes.',
                  style: TextStyle(fontSize: 12, color: koraColors.textMuted),
                ),
              ],
              if (state.status == ScanParcelStatus.result) ...<Widget>[
                const SizedBox(height: AppSpacing.lg),
                _ResultCard(state: state),
              ],
            ],
          );
        },
      ),
    );
  }
}

class _SectionLabel extends StatelessWidget {
  const _SectionLabel(this.text);

  final String text;

  @override
  Widget build(BuildContext context) {
    return Text(
      text.toUpperCase(),
      style: AppTextStyles.eyebrow(context.koraColors.textMuted),
    );
  }
}

class _DirectionToggle extends StatelessWidget {
  const _DirectionToggle({required this.direction, required this.onChanged});

  final ParcelScanDirection direction;
  final ValueChanged<ParcelScanDirection>? onChanged;

  @override
  Widget build(BuildContext context) {
    return Row(
      children: <Widget>[
        Expanded(
          child: _DirectionChip(
            label: 'Chargement',
            icon: Icons.arrow_upward_rounded,
            selected: direction == ParcelScanDirection.load,
            onTap: onChanged == null
                ? null
                : () => onChanged!(ParcelScanDirection.load),
          ),
        ),
        const SizedBox(width: AppSpacing.sm),
        Expanded(
          child: _DirectionChip(
            label: 'Déchargement',
            icon: Icons.arrow_downward_rounded,
            selected: direction == ParcelScanDirection.unload,
            onTap: onChanged == null
                ? null
                : () => onChanged!(ParcelScanDirection.unload),
          ),
        ),
      ],
    );
  }
}

class _DirectionChip extends StatelessWidget {
  const _DirectionChip({
    required this.label,
    required this.icon,
    required this.selected,
    required this.onTap,
  });

  final String label;
  final IconData icon;
  final bool selected;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;
    final Color border = selected ? AppColors.digital : koraColors.line;
    return Material(
      color: selected
          ? AppColors.digital.withValues(alpha: 0.08)
          : koraColors.surface,
      borderRadius: BorderRadius.circular(AppRadius.md),
      child: InkWell(
        borderRadius: BorderRadius.circular(AppRadius.md),
        onTap: onTap,
        child: Container(
          padding: const EdgeInsets.symmetric(vertical: AppSpacing.md),
          decoration: BoxDecoration(
            borderRadius: BorderRadius.circular(AppRadius.md),
            border: Border.all(color: border, width: selected ? 2 : 1),
          ),
          child: Column(
            children: <Widget>[
              Icon(
                icon,
                color: selected ? AppColors.digital : koraColors.textMuted,
              ),
              const SizedBox(height: 4),
              Text(
                label,
                style: TextStyle(
                  fontWeight: FontWeight.w700,
                  fontSize: 13,
                  color: selected ? AppColors.digital : koraColors.textPrimary,
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// Le champ d'arrêt : un faux « select » qui ouvre le sélecteur plein écran
/// façon « D'où partez-vous ? ». Tant que rien n'est choisi, il invite à
/// choisir ; ensuite il affiche l'arrêt retenu (nom + ville).
class _StopField extends StatelessWidget {
  const _StopField({required this.stop, required this.onTap});

  final ParcelStop? stop;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;
    final ParcelStop? s = stop;
    final bool hasCity = s != null && s.city != null && s.city != s.name;

    return Material(
      color: koraColors.surface,
      borderRadius: BorderRadius.circular(AppRadius.md),
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(AppRadius.md),
        child: Container(
          padding: const EdgeInsets.symmetric(
            horizontal: AppSpacing.md,
            vertical: AppSpacing.md,
          ),
          decoration: BoxDecoration(
            borderRadius: BorderRadius.circular(AppRadius.md),
            border: Border.all(
              color: s != null ? AppColors.digital : koraColors.line,
              width: s != null ? 2 : 1,
            ),
          ),
          child: Row(
            children: <Widget>[
              Icon(
                Icons.place_rounded,
                size: 20,
                color: s != null ? AppColors.digital : koraColors.textMuted,
              ),
              const SizedBox(width: AppSpacing.sm),
              Expanded(
                child: s == null
                    ? Text(
                        'Choisir l\'arrêt…',
                        style: TextStyle(color: koraColors.textMuted),
                      )
                    : Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        mainAxisSize: MainAxisSize.min,
                        children: <Widget>[
                          Text(
                            s.name,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: TextStyle(
                              color: koraColors.textPrimary,
                              fontSize: 15,
                              fontWeight: FontWeight.w700,
                            ),
                          ),
                          if (hasCity) ...<Widget>[
                            const SizedBox(height: 2),
                            Text(
                              s.city!,
                              maxLines: 1,
                              overflow: TextOverflow.ellipsis,
                              style: AppTextStyles.caption(
                                koraColors.textMuted,
                              ),
                            ),
                          ],
                        ],
                      ),
              ),
              Icon(
                Icons.unfold_more_rounded,
                size: 20,
                color: koraColors.textMuted,
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _ResultCard extends StatelessWidget {
  const _ResultCard({required this.state});

  final ScanParcelState state;

  @override
  Widget build(BuildContext context) {
    final (Color accent, IconData icon, String title, String message) =
        _content();
    return Container(
      padding: const EdgeInsets.all(AppSpacing.md),
      decoration: BoxDecoration(
        color: accent.withValues(alpha: 0.10),
        borderRadius: BorderRadius.circular(AppRadius.md),
        border: Border.all(color: accent.withValues(alpha: 0.4)),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: <Widget>[
          Icon(icon, color: accent),
          const SizedBox(width: AppSpacing.sm),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: <Widget>[
                Text(
                  title,
                  style: TextStyle(
                    fontWeight: FontWeight.w700,
                    color: context.koraColors.textPrimary,
                  ),
                ),
                const SizedBox(height: 2),
                Text(
                  message,
                  style: TextStyle(
                    fontSize: 13,
                    color: context.koraColors.textPrimary,
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }

  (Color, IconData, String, String) _content() {
    if (state.errorMessage != null) {
      return (
        AppColors.danger,
        Icons.error_outline,
        'Lecture impossible',
        state.errorMessage!,
      );
    }
    if (state.refusalMessage != null) {
      return (
        AppColors.warning,
        Icons.block,
        'QR non reconnu',
        state.refusalMessage!,
      );
    }
    final ParcelScanOutcome? outcome = state.outcome;
    if (outcome == null) {
      return (AppColors.info, Icons.info_outline, 'Scan', '');
    }
    switch (outcome.kind) {
      case ParcelScanOutcomeKind.accepted:
        return (
          AppColors.success,
          Icons.check_circle_outline,
          outcome.reference,
          outcome.message,
        );
      case ParcelScanOutcomeKind.pendingSync:
        return (
          AppColors.warning,
          Icons.cloud_off_outlined,
          '${outcome.reference} — à synchroniser',
          outcome.message,
        );
      case ParcelScanOutcomeKind.duplicate:
        return (
          AppColors.info,
          Icons.info_outline,
          outcome.reference,
          outcome.message,
        );
      case ParcelScanOutcomeKind.conflict:
      case ParcelScanOutcomeKind.rejected:
        return (
          AppColors.danger,
          Icons.report_problem_outlined,
          'Scan refusé',
          outcome.message,
        );
    }
  }
}
