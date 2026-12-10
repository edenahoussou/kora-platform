import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../domain/entities/guichet_catalog.dart';
import '../../domain/entities/guichet_sale_outcome.dart';
import '../cubit/guichet_sale_cubit.dart';
import 'guichet_error_note.dart';

/// Étape tarif : le prix figé par le serveur (prix unitaire × places), puis
/// le choix **Réserver** (tenue sans encaissement) ou **Vendre**
/// (encaissement immédiat). Rien n'est acquis tant que le serveur n'a pas
/// répondu — d'où l'état occupé pendant l'opération.
class GuichetTarifView extends StatelessWidget {
  const GuichetTarifView({super.key});

  @override
  Widget build(BuildContext context) {
    final GuichetSaleCubit cubit = context.read<GuichetSaleCubit>();
    final GuichetSaleState state = context.watch<GuichetSaleCubit>().state;
    final KoraColors koraColors = context.koraColors;

    final GuichetDeparture? departure = state.departure;
    if (departure == null) return const SizedBox.shrink();

    final int count = state.travellers.length;
    final int unit = departure.priceAmount;
    final int total = unit * count;
    final bool busy = state.busy == GuichetSaleBusy.settling;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: <Widget>[
        if (state.errorMessage != null)
          GuichetErrorNote(message: state.errorMessage!),
        Text('Tarif',
            style: AppTextStyles.body(AppColors.kora)
                .copyWith(fontWeight: FontWeight.w800)),
        const SizedBox(height: AppSpacing.md),
        Expanded(
          child: SingleChildScrollView(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: <Widget>[
                KoraCard(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: <Widget>[
                      Text(departure.lineLabel,
                          style: AppTextStyles.titleMedium(
                              koraColors.textPrimary)),
                      const SizedBox(height: 4),
                      Text('${departure.comfortLabel} · ${_time(departure.departsAt)}',
                          style: AppTextStyles.caption(koraColors.textMuted)),
                      const Divider(height: AppSpacing.lg),
                      _Line(
                        label: '${_money(unit)} ${departure.currency} × $count place(s)',
                        value: '${_money(total)} ${departure.currency}',
                        muted: koraColors,
                      ),
                      const SizedBox(height: AppSpacing.sm),
                      _Line(
                        label: 'Total',
                        value: '${_money(total)} ${departure.currency}',
                        strong: true,
                        muted: koraColors,
                      ),
                    ],
                  ),
                ),
                const SizedBox(height: AppSpacing.md),
                KoraCard(
                  variant: KoraCardVariant.mist,
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: <Widget>[
                      _Choice(
                        icon: Icons.bookmark_added_rounded,
                        title: 'Réserver',
                        subtitle: 'Place tenue, billet à payer plus tard.',
                        colors: koraColors,
                      ),
                      const SizedBox(height: AppSpacing.sm),
                      _Choice(
                        icon: Icons.point_of_sale_rounded,
                        title: 'Vendre',
                        subtitle: 'Encaissement immédiat, billet payé.',
                        colors: koraColors,
                      ),
                    ],
                  ),
                ),
              ],
            ),
          ),
        ),
        const SizedBox(height: AppSpacing.sm),
        if (busy)
          const Center(child: KoraLoadingIndicator())
        else
          Row(
            children: <Widget>[
              Expanded(
                child: KoraButton(
                  label: 'Retour',
                  variant: KoraButtonVariant.ghost,
                  onPressed: cubit.back,
                ),
              ),
              const SizedBox(width: AppSpacing.sm),
              Expanded(
                flex: 2,
                child: KoraButton(
                  label: 'Réserver',
                  variant: KoraButtonVariant.secondary,
                  onPressed: () => cubit.settle(GuichetSaleKind.reserved),
                ),
              ),
              const SizedBox(width: AppSpacing.sm),
              Expanded(
                flex: 2,
                child: KoraButton(
                  label: 'Vendre',
                  onPressed: () => cubit.settle(GuichetSaleKind.sold),
                ),
              ),
            ],
          ),
      ],
    );
  }

  static String _time(DateTime d) =>
      '${d.hour.toString().padLeft(2, '0')}:${d.minute.toString().padLeft(2, '0')}';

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
    required this.muted,
    this.strong = false,
  });

  final String label;
  final String value;
  final KoraColors muted;
  final bool strong;

  @override
  Widget build(BuildContext context) {
    final TextStyle labelStyle = strong
        ? AppTextStyles.body(muted.textPrimary).copyWith(fontWeight: FontWeight.w800)
        : AppTextStyles.body(muted.textMuted);
    final TextStyle valueStyle = AppTextStyles.body(
      strong ? AppColors.kora : muted.textPrimary,
    ).copyWith(fontWeight: strong ? FontWeight.w800 : FontWeight.w700);

    return Row(
      mainAxisAlignment: MainAxisAlignment.spaceBetween,
      children: <Widget>[
        Flexible(child: Text(label, style: labelStyle)),
        const SizedBox(width: AppSpacing.sm),
        Text(value, style: valueStyle),
      ],
    );
  }
}

class _Choice extends StatelessWidget {
  const _Choice({
    required this.icon,
    required this.title,
    required this.subtitle,
    required this.colors,
  });

  final IconData icon;
  final String title;
  final String subtitle;
  final KoraColors colors;

  @override
  Widget build(BuildContext context) {
    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: <Widget>[
        Icon(icon, color: AppColors.kora, size: 22),
        const SizedBox(width: AppSpacing.sm),
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: <Widget>[
              Text(title,
                  style: AppTextStyles.body(colors.textPrimary)
                      .copyWith(fontWeight: FontWeight.w800)),
              Text(subtitle,
                  style: AppTextStyles.caption(colors.textMuted)),
            ],
          ),
        ),
      ],
    );
  }
}
