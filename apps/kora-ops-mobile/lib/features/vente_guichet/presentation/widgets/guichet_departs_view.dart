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

    // Un seul défilement d'ensemble, comme la liste des départs de l'app
    // passager : le rappel du trajet défile avec les cartes au lieu de
    // rester figé au-dessus d'un `Expanded`. Sur un écran court (P501), un
    // en-tête fixe + une liste bornée écrasait la hauteur utile ; ici tout
    // s'adapte. `AlwaysScrollableScrollPhysics` garde le geste même quand
    // le contenu (chargement, « aucun départ ») tient dans l'écran.
    return ListView(
      padding: EdgeInsets.zero,
      physics: const AlwaysScrollableScrollPhysics(),
      children: <Widget>[
        if (state.errorMessage != null)
          GuichetErrorNote(message: state.errorMessage!),
        _TrajetRappel(
          criteria: state.criteria,
          seatCount: state.seatCount,
          onReturn: state.onReturn,
        ),
        const SizedBox(height: AppSpacing.md),
        if (loading)
          const Padding(
            padding: EdgeInsets.only(top: AppSpacing.xxl),
            child: Center(child: KoraLoadingIndicator()),
          )
        else if (state.legDepartures.isEmpty)
          _NoDeparture(onReturn: state.onReturn)
        else
          for (int i = 0; i < state.legDepartures.length; i++) ...<Widget>[
            if (i > 0) const SizedBox(height: AppSpacing.md),
            Builder(
              builder: (BuildContext context) {
                final GuichetDeparture d = state.legDepartures[i];
                return DepartureCard(
                  departureTime: _hhmm(d.departsAt),
                  arrivalTime: d.arrivesAt != null ? _hhmm(d.arrivesAt!) : '—',
                  // La carte attend un **nom de ville court** sous l'heure
                  // (comme l'app passager) : lui passer l'adresse complète de
                  // l'arrêt (`originName` = « Cotonou · Saint Michel, Rue… »)
                  // gonflait la colonne et écrasait la durée et l'arrivée.
                  // Les villes propres viennent du trajet composé ; l'arrêt
                  // précis s'affiche aux étapes suivantes (place, récap).
                  origin: _cityFor(
                    state.onReturn
                        ? state.criteria.destination
                        : state.criteria.origin,
                    d.originName,
                  ),
                  destination: _cityFor(
                    state.onReturn
                        ? state.criteria.origin
                        : state.criteria.destination,
                    d.destinationName,
                  ),
                  duration: _duration(d),
                  price: '${_money(d.priceAmount)} ${d.currency}',
                  vehicleLabel: d.comfortLabel,
                  dateLabel: _dateLabel(d.departsAt),
                  seatsAvailable: d.seatsAvailable,
                  seatsTotal: d.seatsTotal,
                  isSoldOut: d.isSoldOut,
                  onTap: d.isSoldOut ? null : () => cubit.chooseDeparture(d),
                );
              },
            ),
          ],
        const SizedBox(height: AppSpacing.xl),
      ],
    );
  }

  /// La ville courte à afficher sous l'heure. On prend le nom de la ville
  /// du trajet composé ; à défaut (cas improbable à cette étape), on retombe
  /// sur le libellé d'arrêt en ne gardant que la ville avant le « · ».
  static String _cityFor(GuichetCity? city, String stopName) {
    final String? name = city?.name;
    if (name != null && name.isNotEmpty) return name;
    return stopName.split(' · ').first;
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
  const _TrajetRappel({
    required this.criteria,
    required this.seatCount,
    required this.onReturn,
  });

  final GuichetSearchCriteria criteria;
  final int seatCount;

  /// Le retour part de la destination de l'aller.
  final bool onReturn;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;
    final String from =
        (onReturn ? criteria.destination : criteria.origin)?.name ?? '—';
    final String to =
        (onReturn ? criteria.origin : criteria.destination)?.name ?? '—';
    final String? sens = !criteria.roundTrip
        ? null
        : onReturn
        ? 'Retour'
        : 'Aller';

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
          if (sens != null) ...<Widget>[
            Text(
              sens.toUpperCase(),
              style: AppTextStyles.caption(
                AppColors.gold,
              ).copyWith(fontWeight: FontWeight.w800, letterSpacing: 0.6),
            ),
            const SizedBox(width: AppSpacing.sm),
          ],
          Expanded(
            child: Text(
              '$from  →  $to',
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: AppTextStyles.body(
                koraColors.textPrimary,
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
  const _NoDeparture({required this.onReturn});

  final bool onReturn;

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
              onReturn
                  ? 'Aucun départ retour à cette date. Revenez en arrière '
                        'pour changer d’aller, ou relancez la recherche avec '
                        'une autre date de retour.'
                  : 'Aucun départ ne relie ces deux villes à cette date.',
              textAlign: TextAlign.center,
              style: AppTextStyles.body(koraColors.textMuted),
            ),
          ],
        ),
      ),
    );
  }
}
