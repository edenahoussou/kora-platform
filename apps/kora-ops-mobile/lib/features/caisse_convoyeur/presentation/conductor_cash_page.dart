import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../../app/theme/app_colors.dart';
import '../../../app/theme/app_radius.dart';
import '../../../app/theme/app_spacing.dart';
import '../../../app/theme/app_text_styles.dart';
import '../../../app/theme/kora_colors.dart';
import '../../../core/services/kora_dialogs.dart';
import '../../../core/widgets/kora_button.dart';
import '../../../core/widgets/screen_header.dart';
import '../../caisse/presentation/caisse_format.dart';
import '../domain/conductor_cash.dart';
import 'conductor_cash_cubit.dart';

/// « Ma caisse » du convoyeur : ce qu'il a encaissé en espèces, ce qu'il
/// doit encore à son agence, et les remises que l'agence a déclarées. Il
/// confirme une remise faite, ou la conteste.
class ConductorCashPage extends StatefulWidget {
  const ConductorCashPage({super.key});

  @override
  State<ConductorCashPage> createState() => _ConductorCashPageState();
}

class _ConductorCashPageState extends State<ConductorCashPage> {
  @override
  void initState() {
    super.initState();
    unawaited(context.read<ConductorCashCubit>().load());
  }

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    final ConductorCashCubit cubit = context.watch<ConductorCashCubit>();
    final ConductorCashState state = cubit.state;
    final ConductorCash? cash = state.cash;

    final Widget body;
    if (cash == null && state.errorMessage == null) {
      body = const Center(child: CircularProgressIndicator());
    } else if (cash == null) {
      body = _Message(
        icon: Icons.cloud_off_rounded,
        text: state.errorMessage!,
        action: KoraButton(label: 'Réessayer', onPressed: cubit.load),
      );
    } else {
      body = RefreshIndicator(
        onRefresh: cubit.load,
        child: ListView(
          padding: const EdgeInsets.fromLTRB(
            AppSpacing.md,
            AppSpacing.md,
            AppSpacing.md,
            AppSpacing.xl,
          ),
          children: <Widget>[
            _Balance(cash: cash),
            if (state.errorMessage != null) ...<Widget>[
              const SizedBox(height: AppSpacing.md),
              Text(
                state.errorMessage!,
                style: AppTextStyles.caption(AppColors.danger),
              ),
            ],
            if (cash.awaitingMe.isNotEmpty) ...<Widget>[
              const SizedBox(height: AppSpacing.lg),
              const _Title('À confirmer'),
              for (final ConductorRemittance r in cash.awaitingMe)
                _AwaitingCard(
                  remittance: r,
                  currency: cash.currency,
                  busy: state.acting == r.uuid,
                ),
            ],
            const SizedBox(height: AppSpacing.lg),
            const _Title('Par départ'),
            if (cash.departures.isEmpty)
              const _Empty('Aucune vente en espèces pour l’instant.')
            else
              for (final ConductorCashDeparture d in cash.departures)
                _DepartureRow(departure: d, currency: cash.currency),
            const SizedBox(height: AppSpacing.lg),
            const _Title('Remises'),
            if (cash.remittances.isEmpty)
              const _Empty('Aucune remise déclarée par l’agence.')
            else
              for (final ConductorRemittance r in cash.remittances)
                _RemittanceRow(remittance: r, currency: cash.currency),
            if (cash.momoDeclared > 0) ...<Widget>[
              const SizedBox(height: AppSpacing.lg),
              Text(
                'Mobile Money déclaré : '
                '${caisseMoney(cash.momoDeclared, cash.currency)}, '
                'rapproché par votre agence.',
                style: AppTextStyles.caption(colors.textMuted),
              ),
            ],
          ],
        ),
      );
    }

    return Scaffold(
      backgroundColor: colors.background,
      appBar: const ScreenHeader(eyebrow: 'Vente guichet', title: 'Ma caisse'),
      body: SafeArea(child: body),
    );
  }
}

class _Balance extends StatelessWidget {
  const _Balance({required this.cash});

  final ConductorCash cash;

  @override
  Widget build(BuildContext context) {
    final String agency = cash.agencyName ?? 'votre agence';

    return Container(
      padding: const EdgeInsets.all(AppSpacing.lg),
      decoration: BoxDecoration(
        color: AppColors.kora,
        borderRadius: BorderRadius.circular(AppRadius.lg),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: <Widget>[
          Text(
            'À REMETTRE À ${agency.toUpperCase()}',
            style: AppTextStyles.eyebrow(AppColors.gold),
          ),
          const SizedBox(height: AppSpacing.sm),
          Text(
            caisseMoney(cash.dueToAgency, cash.currency),
            style: AppTextStyles.heading1(AppColors.white),
          ),
          const SizedBox(height: AppSpacing.md),
          Row(
            children: <Widget>[
              _Figure(
                label: 'Encaissé',
                value: caisseMoney(cash.collected, cash.currency),
              ),
              _Figure(
                label: 'Remis',
                value: caisseMoney(cash.remittedConfirmed, cash.currency),
              ),
              _Figure(
                label: 'En attente',
                value: caisseMoney(cash.declaredPending, cash.currency),
              ),
            ],
          ),
        ],
      ),
    );
  }
}

class _Figure extends StatelessWidget {
  const _Figure({required this.label, required this.value});

  final String label;
  final String value;

  @override
  Widget build(BuildContext context) {
    return Expanded(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: <Widget>[
          Text(
            label,
            style: AppTextStyles.caption(
              AppColors.white.withValues(alpha: 0.7),
            ),
          ),
          const SizedBox(height: 2),
          FittedBox(
            fit: BoxFit.scaleDown,
            alignment: Alignment.centerLeft,
            child: Text(value, style: AppTextStyles.body(AppColors.white)),
          ),
        ],
      ),
    );
  }
}

class _AwaitingCard extends StatelessWidget {
  const _AwaitingCard({
    required this.remittance,
    required this.currency,
    required this.busy,
  });

  final ConductorRemittance remittance;
  final String currency;
  final bool busy;

  Future<void> _confirm(BuildContext context) async {
    final ConductorCashCubit cubit = context.read<ConductorCashCubit>();
    final bool ok = await KoraDialogs.confirm(
      context,
      title: 'Confirmer la remise ?',
      description:
          'Vous attestez avoir remis '
          '${caisseMoney(remittance.amount, currency)} à l’agence.',
    );
    if (ok) await cubit.confirm(remittance);
  }

  Future<void> _reject(BuildContext context) async {
    final ConductorCashCubit cubit = context.read<ConductorCashCubit>();
    final String? reason = await KoraDialogs.prompt(
      context,
      title: 'Contester la remise',
      description: 'Dites à l’agence ce qui ne correspond pas.',
      confirmLabel: 'Contester',
      minLength: 5,
      hintText: 'Ex. : je n’ai remis que 3 500 F',
    );
    if (reason != null) await cubit.reject(remittance, reason.trim());
  }

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    final DateTime? at = remittance.declaredAt;

    return Container(
      margin: const EdgeInsets.only(bottom: AppSpacing.sm),
      padding: const EdgeInsets.all(AppSpacing.md),
      decoration: BoxDecoration(
        color: colors.surface,
        borderRadius: BorderRadius.circular(AppRadius.lg),
        border: Border.all(color: AppColors.gold),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: <Widget>[
          Text(
            caisseMoney(remittance.amount, currency),
            style: AppTextStyles.heading2(colors.textPrimary),
          ),
          const SizedBox(height: 2),
          Text(
            <String>[
              if (remittance.declaredBy != null)
                'Déclarée par ${remittance.declaredBy}',
              if (at != null) caisseDateTime(at),
            ].join(' · '),
            style: AppTextStyles.caption(colors.textMuted),
          ),
          const SizedBox(height: AppSpacing.md),
          Row(
            children: <Widget>[
              Expanded(
                child: KoraButton(
                  label: 'Contester',
                  variant: KoraButtonVariant.ghost,
                  onPressed: busy ? null : () => _reject(context),
                ),
              ),
              const SizedBox(width: AppSpacing.sm),
              Expanded(
                child: KoraButton(
                  label: 'Confirmer',
                  isLoading: busy,
                  onPressed: busy ? null : () => _confirm(context),
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }
}

class _DepartureRow extends StatelessWidget {
  const _DepartureRow({required this.departure, required this.currency});

  final ConductorCashDeparture departure;
  final String currency;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    final DateTime? on = departure.departsOn;
    final String when = <String>[
      if (on != null)
        '${on.day.toString().padLeft(2, '0')}/'
            '${on.month.toString().padLeft(2, '0')}',
      if (departure.departureTime != null) departure.departureTime!,
    ].join(' · ');

    return _Row(
      title: departure.lineCode,
      subtitle:
          '$when · ${departure.salesCount} '
          'vente${departure.salesCount > 1 ? 's' : ''}',
      amount: caisseMoney(departure.collected, currency),
      note: departure.outstanding > 0
          ? 'Reste ${caisseMoney(departure.outstanding, currency)}'
          : 'Soldé',
      noteColor: departure.outstanding > 0
          ? AppColors.warning
          : AppColors.success,
      colors: colors,
    );
  }
}

class _RemittanceRow extends StatelessWidget {
  const _RemittanceRow({required this.remittance, required this.currency});

  final ConductorRemittance remittance;
  final String currency;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    final DateTime? at = remittance.declaredAt;
    final Color tone = switch (remittance.status) {
      'confirmed' => AppColors.success,
      'rejected' || 'cancelled' => AppColors.danger,
      _ => AppColors.warning,
    };

    return _Row(
      title: remittance.reference ?? 'Remise',
      subtitle: <String>[
        if (at != null) caisseDateTime(at),
        if (remittance.rejectionReason != null) remittance.rejectionReason!,
      ].join(' · '),
      amount: caisseMoney(remittance.amount, currency),
      note: remittance.statusLabel,
      noteColor: tone,
      colors: colors,
    );
  }
}

class _Row extends StatelessWidget {
  const _Row({
    required this.title,
    required this.subtitle,
    required this.amount,
    required this.note,
    required this.noteColor,
    required this.colors,
  });

  final String title;
  final String subtitle;
  final String amount;
  final String note;
  final Color noteColor;
  final KoraColors colors;

  @override
  Widget build(BuildContext context) {
    return Container(
      margin: const EdgeInsets.only(bottom: AppSpacing.sm),
      padding: const EdgeInsets.all(AppSpacing.md),
      decoration: BoxDecoration(
        color: colors.surface,
        borderRadius: BorderRadius.circular(AppRadius.md),
        border: Border.all(color: colors.line),
      ),
      child: Row(
        children: <Widget>[
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: <Widget>[
                Text(
                  title,
                  style: AppTextStyles.titleMedium(colors.textPrimary),
                ),
                if (subtitle.isNotEmpty) ...<Widget>[
                  const SizedBox(height: 2),
                  Text(
                    subtitle,
                    maxLines: 2,
                    overflow: TextOverflow.ellipsis,
                    style: AppTextStyles.caption(colors.textMuted),
                  ),
                ],
              ],
            ),
          ),
          const SizedBox(width: AppSpacing.sm),
          Column(
            crossAxisAlignment: CrossAxisAlignment.end,
            children: <Widget>[
              Text(amount, style: AppTextStyles.body(colors.textPrimary)),
              const SizedBox(height: 2),
              Text(note, style: AppTextStyles.caption(noteColor)),
            ],
          ),
        ],
      ),
    );
  }
}

class _Title extends StatelessWidget {
  const _Title(this.text);

  final String text;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(bottom: AppSpacing.sm),
      child: Text(
        text,
        style: AppTextStyles.titleMedium(context.koraColors.textPrimary),
      ),
    );
  }
}

class _Empty extends StatelessWidget {
  const _Empty(this.text);

  final String text;

  @override
  Widget build(BuildContext context) {
    return Text(
      text,
      style: AppTextStyles.caption(context.koraColors.textMuted),
    );
  }
}

class _Message extends StatelessWidget {
  const _Message({
    required this.icon,
    required this.text,
    required this.action,
  });

  final IconData icon;
  final String text;
  final Widget action;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;

    return Padding(
      padding: const EdgeInsets.all(AppSpacing.lg),
      child: Column(
        mainAxisAlignment: MainAxisAlignment.center,
        children: <Widget>[
          Icon(icon, size: 48, color: colors.textMuted),
          const SizedBox(height: AppSpacing.md),
          Text(
            text,
            textAlign: TextAlign.center,
            style: AppTextStyles.body(colors.textMuted),
          ),
          const SizedBox(height: AppSpacing.lg),
          action,
        ],
      ),
    );
  }
}
