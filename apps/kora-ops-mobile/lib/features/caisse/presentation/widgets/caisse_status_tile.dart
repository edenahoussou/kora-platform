import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:go_router/go_router.dart';

import '../../../../app/router/app_routes.dart';
import '../../../../app/theme/app_colors.dart';
import '../../../../app/theme/app_radius.dart';
import '../../../../app/theme/app_spacing.dart';
import '../../../../app/theme/app_text_styles.dart';
import '../../../../app/theme/kora_colors.dart';
import '../../../../injection/injection.dart';
import '../../domain/entities/cash_session.dart';
import '../caisse_format.dart';
import '../cubit/caisse_cubit.dart';

/// Rappel de la caisse sur l'accueil, sous le compositeur de vente :
/// ouverte (et ce qu'elle contient), fermée, ou en attente de validation.
/// Un appui ouvre « Ma caisse ».
class CaisseStatusTile extends StatefulWidget {
  const CaisseStatusTile({super.key});

  @override
  State<CaisseStatusTile> createState() => _CaisseStatusTileState();
}

class _CaisseStatusTileState extends State<CaisseStatusTile> {
  final CaisseCubit _cubit = getIt<CaisseCubit>();

  @override
  void initState() {
    super.initState();
    unawaited(_cubit.load());
  }

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;

    return BlocBuilder<CaisseCubit, CaisseState>(
      bloc: _cubit,
      builder: (BuildContext context, CaisseState state) {
        // Serveur sans caisse mobile : rien à montrer, la vente garde le
        // paiement Mobile Money existant.
        if (state.unavailable) return const SizedBox.shrink();
        final CashSession? session = state.session;
        final DateTime now = DateTime.now();

        final (
          Color accent,
          IconData icon,
          String title,
          String detail,
        ) = switch (session) {
          _ when !state.loaded => (
            colors.textMuted,
            Icons.point_of_sale_rounded,
            'Ma caisse',
            'Lecture de votre caisse…',
          ),
          null when state.overview == null => (
            AppColors.danger,
            Icons.cloud_off_rounded,
            'Caisse indisponible',
            state.errorMessage ?? 'Touchez pour réessayer.',
          ),
          final CashSession s when s.isStale(now) => (
            AppColors.danger,
            Icons.warning_amber_rounded,
            'Caisse d’un jour précédent',
            'Fermez-la avant de vendre.',
          ),
          final CashSession s when s.isOpen => (
            AppColors.success,
            Icons.lock_open_rounded,
            'Caisse ouverte',
            'Espèces ${caisseMoney(s.totalCash)} · '
                'Mobile Money ${caisseMoney(s.totalMobileMoney)}',
          ),
          final CashSession s when s.isPendingApproval => (
            AppColors.warning,
            Icons.hourglass_top_rounded,
            'Caisse en attente de validation',
            'Ouvrez une nouvelle caisse pour vendre.',
          ),
          _ => (
            AppColors.warning,
            Icons.lock_rounded,
            'Caisse fermée',
            'Ouvrez votre caisse pour encaisser.',
          ),
        };

        return Material(
          color: colors.surface,
          borderRadius: BorderRadius.circular(AppRadius.lg),
          child: InkWell(
            borderRadius: BorderRadius.circular(AppRadius.lg),
            onTap: () async {
              await context.push(AppRoutes.caisse);
              if (mounted) unawaited(_cubit.load());
            },
            child: Container(
              padding: const EdgeInsets.all(AppSpacing.md),
              decoration: BoxDecoration(
                borderRadius: BorderRadius.circular(AppRadius.lg),
                border: Border.all(color: colors.line),
              ),
              child: Row(
                children: <Widget>[
                  Container(
                    width: 42,
                    height: 42,
                    decoration: BoxDecoration(
                      color: accent.withValues(alpha: 0.12),
                      shape: BoxShape.circle,
                    ),
                    child: Icon(icon, color: accent),
                  ),
                  const SizedBox(width: AppSpacing.md),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: <Widget>[
                        Text(
                          title,
                          style: AppTextStyles.titleMedium(colors.textPrimary),
                        ),
                        const SizedBox(height: 2),
                        Text(
                          detail,
                          maxLines: 2,
                          overflow: TextOverflow.ellipsis,
                          style: AppTextStyles.caption(colors.textMuted),
                        ),
                      ],
                    ),
                  ),
                  Icon(Icons.chevron_right_rounded, color: colors.textMuted),
                ],
              ),
            ),
          ),
        );
      },
    );
  }
}
