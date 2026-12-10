import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:go_router/go_router.dart';

import '../../domain/entities/guichet_sale_outcome.dart';
import '../cubit/guichet_sale_cubit.dart';

/// Dernière étape : le billet émis par le serveur. Réservation (place tenue,
/// billet à payer) ou vente (encaissée) — la référence, le montant et
/// l'échéance de tenue viennent du serveur.
class GuichetBilletView extends StatelessWidget {
  const GuichetBilletView({super.key});

  @override
  Widget build(BuildContext context) {
    final GuichetSaleState state = context.watch<GuichetSaleCubit>().state;
    final KoraColors koraColors = context.koraColors;
    final GuichetSaleOutcome? outcome = state.outcome;
    if (outcome == null) return const SizedBox.shrink();

    final bool reserved = outcome.isReserved;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: <Widget>[
        Expanded(
          child: SingleChildScrollView(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: <Widget>[
                const SizedBox(height: AppSpacing.md),
                Center(
                  child: Container(
                    width: 72,
                    height: 72,
                    decoration: BoxDecoration(
                      color: (reserved ? AppColors.gold : AppColors.kora)
                          .withValues(alpha: 0.12),
                      shape: BoxShape.circle,
                    ),
                    child: Icon(
                      reserved
                          ? Icons.bookmark_added_rounded
                          : Icons.check_circle_rounded,
                      size: 40,
                      color: reserved ? AppColors.gold : AppColors.kora,
                    ),
                  ),
                ),
                const SizedBox(height: AppSpacing.md),
                Text(
                  reserved ? 'Place réservée' : 'Billet vendu',
                  textAlign: TextAlign.center,
                  style: AppTextStyles.heading2(koraColors.textPrimary),
                ),
                const SizedBox(height: 4),
                Text(
                  reserved
                      ? 'Place tenue — le billet reste à payer.'
                      : 'Encaissement confirmé.',
                  textAlign: TextAlign.center,
                  style: AppTextStyles.body(koraColors.textMuted),
                ),
                const SizedBox(height: AppSpacing.lg),
                KoraCard(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: <Widget>[
                      _Line(label: 'Référence', value: outcome.reference,
                          colors: koraColors, strong: true),
                      const Divider(height: AppSpacing.lg),
                      _Line(label: 'Trajet', value: outcome.lineLabel,
                          colors: koraColors),
                      const SizedBox(height: AppSpacing.sm),
                      _Line(
                        label: 'Départ',
                        value: _dateTime(outcome.departsAt),
                        colors: koraColors,
                      ),
                      const SizedBox(height: AppSpacing.sm),
                      _Line(
                        label: 'Place(s)',
                        value: outcome.seatCodes.join(' · '),
                        colors: koraColors,
                      ),
                      const SizedBox(height: AppSpacing.sm),
                      _Line(
                        label: reserved ? 'Montant à payer' : 'Montant encaissé',
                        value: '${_money(outcome.totalAmount)} ${outcome.currency}',
                        colors: koraColors,
                        strong: true,
                      ),
                      if (reserved && outcome.holdUntil != null) ...<Widget>[
                        const SizedBox(height: AppSpacing.sm),
                        _Line(
                          label: 'Tenue jusqu\u2019à',
                          value: _dateTime(outcome.holdUntil!),
                          colors: koraColors,
                        ),
                      ],
                    ],
                  ),
                ),
              ],
            ),
          ),
        ),
        const SizedBox(height: AppSpacing.sm),
        KoraButton(
          label: 'Terminer',
          onPressed: () {
            if (context.canPop()) {
              context.pop();
            }
          },
        ),
      ],
    );
  }

  static String _dateTime(DateTime d) {
    const List<String> months = <String>[
      'janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin',
      'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.',
    ];
    final String hh = d.hour.toString().padLeft(2, '0');
    final String mm = d.minute.toString().padLeft(2, '0');
    return '${d.day} ${months[d.month - 1]} ${d.year} · $hh:$mm';
  }

  static String _money(int amount) {
    final String s = amount.toString();
    final StringBuffer out = StringBuffer();
    for (int i = 0; i < s.length; i++) {
      if (i > 0 && (s.length - i) % 3 == 0) out.write(' ');
      out.write(s[i]);
    }
    return out.toString();
  }
}

class _Line extends StatelessWidget {
  const _Line({
    required this.label,
    required this.value,
    required this.colors,
    this.strong = false,
  });

  final String label;
  final String value;
  final KoraColors colors;
  final bool strong;

  @override
  Widget build(BuildContext context) {
    return Row(
      mainAxisAlignment: MainAxisAlignment.spaceBetween,
      crossAxisAlignment: CrossAxisAlignment.start,
      children: <Widget>[
        Text(label, style: AppTextStyles.body(colors.textMuted)),
        const SizedBox(width: AppSpacing.sm),
        Flexible(
          child: Text(
            value,
            textAlign: TextAlign.right,
            style: AppTextStyles.body(
              strong ? AppColors.kora : colors.textPrimary,
            ).copyWith(fontWeight: strong ? FontWeight.w800 : FontWeight.w700),
          ),
        ),
      ],
    );
  }
}
