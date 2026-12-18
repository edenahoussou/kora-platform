import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:go_router/go_router.dart';

import '../../../app/router/app_routes.dart';
import '../../../app/theme/app_colors.dart';
import '../../../app/theme/app_radius.dart';
import '../../../app/theme/app_spacing.dart';
import '../../../app/theme/app_text_styles.dart';
import '../../../app/theme/kora_colors.dart';
import '../../../injection/injection.dart';
import '../../caisse/presentation/caisse_format.dart';
import '../data/conductor_cash_repository.dart';
import '../domain/conductor_cash.dart';
import 'conductor_cash_cubit.dart';

/// Rappel de la caisse du convoyeur sur l'accueil : ce qu'il doit à son
/// agence, et les remises qui attendent sa confirmation.
class ConductorCashTile extends StatefulWidget {
  const ConductorCashTile({super.key});

  @override
  State<ConductorCashTile> createState() => _ConductorCashTileState();
}

class _ConductorCashTileState extends State<ConductorCashTile> {
  late final ConductorCashCubit _cubit = ConductorCashCubit(
    getIt<ConductorCashRepository>(),
  );

  @override
  void initState() {
    super.initState();
    unawaited(_cubit.load());
  }

  @override
  void dispose() {
    unawaited(_cubit.close());
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;

    return BlocBuilder<ConductorCashCubit, ConductorCashState>(
      bloc: _cubit,
      builder: (BuildContext context, ConductorCashState state) {
        final ConductorCash? cash = state.cash;
        final int awaiting = cash?.awaitingMe.length ?? 0;
        final (
          Color accent,
          IconData icon,
          String title,
          String detail,
        ) = switch (cash) {
          null when state.errorMessage != null => (
            AppColors.danger,
            Icons.cloud_off_rounded,
            'Caisse indisponible',
            state.errorMessage!,
          ),
          null => (
            colors.textMuted,
            Icons.point_of_sale_rounded,
            'Ma caisse',
            'Lecture de votre caisse…',
          ),
          final ConductorCash c when awaiting > 0 => (
            AppColors.gold,
            Icons.handshake_rounded,
            'Remise à confirmer',
            '$awaiting remise${awaiting > 1 ? 's' : ''} déclarée'
                '${awaiting > 1 ? 's' : ''} par l’agence · '
                'Reste ${caisseMoney(c.dueToAgency, c.currency)}',
          ),
          final ConductorCash c when c.dueToAgency > 0 => (
            AppColors.warning,
            Icons.payments_rounded,
            'À remettre à l’agence',
            caisseMoney(c.dueToAgency, c.currency),
          ),
          _ => (
            AppColors.success,
            Icons.check_circle_rounded,
            'Caisse à jour',
            'Rien à remettre à l’agence.',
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
