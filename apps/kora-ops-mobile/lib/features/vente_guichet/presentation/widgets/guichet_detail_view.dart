import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../domain/entities/guichet_catalog.dart';
import '../cubit/guichet_sale_cubit.dart';
import 'guichet_error_note.dart';

const List<String> _frMonthsLong = <String>[
  'janvier', 'février', 'mars', 'avril', 'mai', 'juin',
  'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre',
];

/// Services à bord affichés par défaut (le départ démo n'en porte pas le
/// détail). Mêmes trois que la carte de recherche passager.
const List<({IconData icon, String label})> _services =
    <({IconData icon, String label})>[
  (icon: Icons.wifi_rounded, label: 'Wi-Fi'),
  (icon: Icons.ac_unit_rounded, label: 'Climatisation'),
  (icon: Icons.usb_rounded, label: 'USB'),
];

/// Détail d'un départ, avant le choix du siège — **réplique de l'écran
/// détail passager** : carte navy KORA (places restantes, trajet en grand,
/// date, prix), puis « Votre confort à bord » en tuiles de services.
class GuichetDetailView extends StatelessWidget {
  const GuichetDetailView({super.key});

  @override
  Widget build(BuildContext context) {
    final GuichetSaleCubit cubit = context.read<GuichetSaleCubit>();
    final GuichetSaleState state = context.watch<GuichetSaleCubit>().state;
    final KoraColors koraColors = context.koraColors;

    final GuichetDeparture? d = state.departure;
    if (d == null) return const SizedBox.shrink();

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: <Widget>[
        if (state.errorMessage != null)
          GuichetErrorNote(message: state.errorMessage!),
        Expanded(
          child: ListView(
            padding: EdgeInsets.zero,
            children: <Widget>[
              _TripCard(departure: d),
              const SizedBox(height: AppSpacing.lg),
              Text(
                'Votre confort à bord',
                style: AppTextStyles.titleMedium(koraColors.textPrimary),
              ),
              const SizedBox(height: AppSpacing.sm),
              _ServiceGrid(),
            ],
          ),
        ),
        const SizedBox(height: AppSpacing.sm),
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
                label: 'Choisir le siège',
                onPressed: cubit.loadSeats,
              ),
            ),
          ],
        ),
      ],
    );
  }
}

/// Carte navy KORA : places restantes (badge), trajet en grand, durée,
/// date et prix total — comme la `.card.navy` du détail passager.
class _TripCard extends StatelessWidget {
  const _TripCard({required this.departure});

  final GuichetDeparture departure;

  @override
  Widget build(BuildContext context) {
    final GuichetDeparture d = departure;

    return KoraCard(
      variant: KoraCardVariant.navy,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: <Widget>[
          Row(
            children: <Widget>[
              KoraTag(
                label: d.isSoldOut
                    ? 'Complet'
                    : '${d.seatsAvailable} place(s)',
                variant: d.isSoldOut
                    ? KoraTagVariant.danger
                    : KoraTagVariant.gold,
              ),
              const SizedBox(width: AppSpacing.sm),
              KoraTag(label: d.comfortLabel),
            ],
          ),
          const SizedBox(height: 23),
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: <Widget>[
              _TimePoint(
                time: _hhmm(d.departsAt),
                city: d.originName,
                alignEnd: false,
              ),
              const SizedBox(width: AppSpacing.md),
              Expanded(
                child: Column(
                  children: <Widget>[
                    Text(
                      _duration(d),
                      style: TextStyle(
                        color: AppColors.white.withValues(alpha: 0.55),
                        fontSize: 10,
                      ),
                    ),
                    const SizedBox(height: 6),
                    Container(
                      height: 2,
                      color: AppColors.white.withValues(alpha: 0.2),
                    ),
                  ],
                ),
              ),
              const SizedBox(width: AppSpacing.md),
              if (d.arrivesAt != null)
                _TimePoint(
                  time: _hhmm(d.arrivesAt!),
                  city: d.destinationName,
                  alignEnd: true,
                ),
            ],
          ),
          const SizedBox(height: AppSpacing.lg),
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: <Widget>[
              Flexible(
                child: Text(
                  _dateLong(d.departsAt),
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: TextStyle(
                    color: AppColors.white.withValues(alpha: 0.65),
                    fontSize: 11,
                  ),
                ),
              ),
              const SizedBox(width: AppSpacing.sm),
              Text(
                '${_money(d.priceAmount)} ${d.currency}',
                style: const TextStyle(
                  color: AppColors.white,
                  fontSize: 15,
                  fontWeight: FontWeight.w900,
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }

  static String _hhmm(DateTime d) =>
      '${d.hour.toString().padLeft(2, '0')}:${d.minute.toString().padLeft(2, '0')}';

  static String _dateLong(DateTime d) =>
      '${d.day} ${_frMonthsLong[d.month - 1]} ${d.year}';

  static String _duration(GuichetDeparture d) {
    if (d.arrivesAt == null) return '';
    final Duration diff = d.arrivesAt!.difference(d.departsAt);
    final int h = diff.inHours;
    final int m = diff.inMinutes % 60;
    return m == 0 ? '≈ $h h' : '≈ $h h ${m.toString().padLeft(2, '0')}';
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

class _TimePoint extends StatelessWidget {
  const _TimePoint({
    required this.time,
    required this.city,
    required this.alignEnd,
  });

  final String time;
  final String city;
  final bool alignEnd;

  @override
  Widget build(BuildContext context) {
    return Column(
      crossAxisAlignment:
          alignEnd ? CrossAxisAlignment.end : CrossAxisAlignment.start,
      mainAxisSize: MainAxisSize.min,
      children: <Widget>[
        Text(
          time,
          style: const TextStyle(
            color: AppColors.white,
            fontSize: 18,
            fontWeight: FontWeight.w900,
          ),
        ),
        const SizedBox(height: 2),
        Text(
          city,
          style: TextStyle(
            color: AppColors.white.withValues(alpha: 0.6),
            fontSize: 9,
          ),
        ),
      ],
    );
  }
}

/// Tuiles de services à bord, en ligne de trois — comme `.quick-grid` du
/// détail passager.
class _ServiceGrid extends StatelessWidget {
  static const int _columns = 3;
  static const double _gap = 10;

  @override
  Widget build(BuildContext context) {
    return LayoutBuilder(
      builder: (BuildContext context, BoxConstraints constraints) {
        final double width =
            (constraints.maxWidth - _gap * (_columns - 1)) / _columns;

        return Wrap(
          spacing: _gap,
          runSpacing: _gap,
          children: <Widget>[
            for (final ({IconData icon, String label}) s in _services)
              SizedBox(
                width: width,
                child: _ServiceTile(icon: s.icon, label: s.label),
              ),
          ],
        );
      },
    );
  }
}

class _ServiceTile extends StatelessWidget {
  const _ServiceTile({required this.icon, required this.label});

  final IconData icon;
  final String label;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return Container(
      constraints: const BoxConstraints(minHeight: 84),
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 13),
      decoration: BoxDecoration(
        color: koraColors.surface,
        borderRadius: BorderRadius.circular(17),
        border: Border.all(color: koraColors.line),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisAlignment: MainAxisAlignment.spaceBetween,
        children: <Widget>[
          Icon(icon, size: 20, color: AppColors.kora),
          Text(
            label,
            style: AppTextStyles.caption(koraColors.textPrimary)
                .copyWith(fontWeight: FontWeight.w700),
          ),
        ],
      ),
    );
  }
}
