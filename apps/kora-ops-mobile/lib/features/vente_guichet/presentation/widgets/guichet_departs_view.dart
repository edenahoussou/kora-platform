import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../domain/entities/guichet_catalog.dart';
import '../cubit/guichet_sale_cubit.dart';
import 'guichet_error_note.dart';

const List<String> _frMonthsShort = <String>[
  'janv.',
  'févr.',
  'mars',
  'avr.',
  'mai',
  'juin',
  'juil.',
  'août',
  'sept.',
  'oct.',
  'nov.',
  'déc.',
];

/// Première étape du guichet : les départs trouvés, avec la **vraie carte
/// de départ du design-system** (`DepartureCard`) — celle de l'app
/// passager. Le trajet, la date et le nombre de voyageurs ont été composés
/// à l'accueil.
class GuichetDepartsView extends StatelessWidget {
  const GuichetDepartsView({super.key});

  @override
  Widget build(BuildContext context) {
    final GuichetSaleCubit cubit = context.read<GuichetSaleCubit>();
    final GuichetSaleState state = context.watch<GuichetSaleCubit>().state;

    final bool loading = state.busy == GuichetSaleBusy.searching;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: <Widget>[
        if (state.errorMessage != null)
          GuichetErrorNote(message: state.errorMessage!),
        _TrajetRappel(criteria: state.criteria, seatCount: state.seatCount),
        const SizedBox(height: AppSpacing.md),
        Expanded(
          child: loading
              ? const Center(child: KoraLoadingIndicator())
              : state.departures.isEmpty
              ? _NoDeparture()
              : ListView.separated(
                  padding: EdgeInsets.zero,
                  itemCount: state.departures.length,
                  separatorBuilder: (_, __) =>
                      const SizedBox(height: AppSpacing.md),
                  itemBuilder: (BuildContext context, int i) {
                    final GuichetDeparture d = state.departures[i];
                    return DepartureCard(
                      departureTime: _hhmm(d.departsAt),
                      arrivalTime: d.arrivesAt != null
                          ? _hhmm(d.arrivesAt!)
                          : '—',
                      origin: d.originName,
                      destination: d.destinationName,
                      duration: _duration(d),
                      price: '${_money(d.priceAmount)} ${d.currency}',
                      vehicleLabel: d.comfortLabel,
                      dateLabel: _dateLabel(d.departsAt),
                      seatsAvailable: d.seatsAvailable,
                      seatsTotal: d.seatsTotal,
                      isSoldOut: d.isSoldOut,
                      onTap: d.isSoldOut
                          ? null
                          : () => cubit.chooseDeparture(d),
                    );
                  },
                ),
        ),
      ],
    );
  }

  static String _hhmm(DateTime d) =>
      '${d.hour.toString().padLeft(2, '0')}:${d.minute.toString().padLeft(2, '0')}';

  static String _dateLabel(DateTime d) =>
      '${d.day} ${_frMonthsShort[d.month - 1]}';

  static String _duration(GuichetDeparture d) {
    if (d.arrivesAt == null) return '';
    final Duration diff = d.arrivesAt!.difference(d.departsAt);
    final int h = diff.inHours;
    final int m = diff.inMinutes % 60;
    return m == 0 ? '${h}h' : '${h}h$m';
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

class _TrajetRappel extends StatelessWidget {
  const _TrajetRappel({required this.criteria, required this.seatCount});

  final GuichetSearchCriteria criteria;
  final int seatCount;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return Container(
      padding: const EdgeInsets.symmetric(
        horizontal: AppSpacing.md,
        vertical: AppSpacing.sm + 2,
      ),
      decoration: BoxDecoration(
        color: koraColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.lg),
      ),
      child: Row(
        children: <Widget>[
          const Icon(
            Icons.directions_bus_rounded,
            size: 18,
            color: AppColors.gold,
          ),
          const SizedBox(width: AppSpacing.sm),
          Expanded(
            child: Text(
              '${criteria.origin?.name ?? '—'}  →  ${criteria.destination?.name ?? '—'}',
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: AppTextStyles.body(
                AppColors.kora,
              ).copyWith(fontWeight: FontWeight.w800),
            ),
          ),
          Text(
            seatCount == 1 ? '1 place' : '$seatCount places',
            style: AppTextStyles.caption(koraColors.textMuted),
          ),
        ],
      ),
    );
  }
}

class _NoDeparture extends StatelessWidget {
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
              Icons.directions_bus_filled_outlined,
              size: 38,
              color: koraColors.textMuted,
            ),
            const SizedBox(height: AppSpacing.md),
            Text(
              'Aucun départ ne relie ces deux villes à cette date.',
              textAlign: TextAlign.center,
              style: AppTextStyles.body(koraColors.textMuted),
            ),
          ],
        ),
      ),
    );
  }
}
