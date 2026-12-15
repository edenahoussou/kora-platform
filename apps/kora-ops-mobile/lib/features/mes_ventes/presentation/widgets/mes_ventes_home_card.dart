import 'dart:async';

import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';

import '../../../../app/router/app_routes.dart';
import '../../../../app/theme/app_colors.dart';
import '../../../../app/theme/app_radius.dart';
import '../../../../app/theme/app_spacing.dart';
import '../../../../app/theme/app_text_styles.dart';
import '../../../../injection/injection.dart';
import '../../../caisse/presentation/caisse_format.dart';
import '../../data/mes_ventes_repository.dart';
import '../../domain/entities/counter_sale.dart';

/// Accès à « Mes ventes » depuis l'accueil, dessiné comme la carte
/// « Suivi de position » : le bilan du jour, un appui ouvre la liste.
class MesVentesHomeCard extends StatefulWidget {
  const MesVentesHomeCard({super.key});

  @override
  State<MesVentesHomeCard> createState() => _MesVentesHomeCardState();
}

class _MesVentesHomeCardState extends State<MesVentesHomeCard> {
  final MesVentesRepository _repository = getIt<MesVentesRepository>();
  late CounterSalesSummary _today = _repository.today();
  StreamSubscription<void>? _changes;

  @override
  void initState() {
    super.initState();
    _changes = _repository.changes.listen((_) => _read());
  }

  void _read() {
    if (mounted) setState(() => _today = _repository.today());
  }

  @override
  void dispose() {
    unawaited(_changes?.cancel());
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final CounterSalesSummary today = _today;
    final String title = today.count == 0
        ? 'Aucune vente payée aujourd’hui'
        : '${today.count} vente${today.count > 1 ? 's' : ''} aujourd’hui · '
              '${caisseMoney(today.collected, today.currency)}';
    final String subtitle = today.awaiting > 0
        ? '${today.awaiting} en attente de paiement · voir les billets vendus'
        : 'Billets vendus, statuts et argent en caisse.';

    return Material(
      color: AppColors.kora,
      borderRadius: BorderRadius.circular(AppRadius.lg),
      child: InkWell(
        borderRadius: BorderRadius.circular(AppRadius.lg),
        onTap: () async {
          await context.push(AppRoutes.mesVentes);
          _read();
        },
        child: Padding(
          padding: const EdgeInsets.all(AppSpacing.md),
          child: Row(
            children: <Widget>[
              Container(
                padding: const EdgeInsets.all(10),
                decoration: const BoxDecoration(
                  color: AppColors.gold,
                  shape: BoxShape.circle,
                ),
                child: const Icon(
                  Icons.receipt_long_rounded,
                  color: AppColors.onGold,
                  size: 20,
                ),
              ),
              const SizedBox(width: AppSpacing.md),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: <Widget>[
                    Text(
                      'MES VENTES',
                      style: AppTextStyles.eyebrow(AppColors.gold),
                    ),
                    const SizedBox(height: 2),
                    Text(
                      title,
                      style: const TextStyle(
                        color: AppColors.white,
                        fontWeight: FontWeight.w700,
                        fontSize: 14,
                      ),
                    ),
                    Text(
                      subtitle,
                      style: TextStyle(
                        color: AppColors.white.withValues(alpha: 0.65),
                        fontSize: 11,
                      ),
                    ),
                  ],
                ),
              ),
              Container(
                padding: const EdgeInsets.all(8),
                decoration: const BoxDecoration(
                  color: AppColors.gold,
                  shape: BoxShape.circle,
                ),
                child: const Icon(
                  Icons.arrow_forward,
                  color: AppColors.onGold,
                  size: 16,
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
