import 'package:flutter/material.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import 'kora_calendar.dart';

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
const List<String> _frMonthsLong = <String>[
  'Janvier',
  'Février',
  'Mars',
  'Avril',
  'Mai',
  'Juin',
  'Juillet',
  'Août',
  'Septembre',
  'Octobre',
  'Novembre',
  'Décembre',
];

/// Choix de la date du voyage — porté de l'écran passager
/// (`date_picker_page.dart`) : en-tête, calendrier mensuel dans une card,
/// note, bouton de confirmation. Écran plein, sans bottom nav ; renvoie la
/// date choisie via `pop`.
class GuichetDatePickerPage extends StatefulWidget {
  const GuichetDatePickerPage({
    required this.selected,
    required this.today,
    this.monthsAhead = 6,
    this.title = 'Quand part le voyageur ?',
    super.key,
  });

  final DateTime selected;
  final DateTime today;
  final int monthsAhead;

  /// En-tête de la page (« Quand rentre le voyageur ? » pour le retour).
  final String title;

  @override
  State<GuichetDatePickerPage> createState() => _GuichetDatePickerPageState();
}

class _GuichetDatePickerPageState extends State<GuichetDatePickerPage> {
  late DateTime _selected = _dayOf(widget.selected);
  late DateTime _visibleMonth = DateTime(_selected.year, _selected.month);

  static DateTime _dayOf(DateTime d) => DateTime(d.year, d.month, d.day);

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return Scaffold(
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 18),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: <Widget>[
              _Header(
                eyebrow:
                    '${_frMonthsLong[_visibleMonth.month - 1]} ${_visibleMonth.year}',
                title: widget.title,
              ),
              Expanded(
                child: ListView(
                  padding: EdgeInsets.zero,
                  children: <Widget>[
                    KoraCard(
                      child: KoraCalendar(
                        selected: _selected,
                        firstSelectable: widget.today,
                        lastSelectable: DateTime(
                          widget.today.year,
                          widget.today.month + widget.monthsAhead,
                          DateTime(
                            widget.today.year,
                            widget.today.month + widget.monthsAhead + 1,
                            0,
                          ).day,
                        ),
                        onSelect: (DateTime day) =>
                            setState(() => _selected = day),
                        onMonthChanged: (DateTime month) =>
                            setState(() => _visibleMonth = month),
                      ),
                    ),
                    const SizedBox(height: 13),
                    KoraCard(
                      variant: KoraCardVariant.mist,
                      child: Text(
                        'Les départs sont ouverts jusqu\u2019à '
                        '${widget.monthsAhead} mois. Le doré marque le jour choisi.',
                        style: AppTextStyles.body(koraColors.textMuted),
                      ),
                    ),
                    const SizedBox(height: AppSpacing.lg),
                  ],
                ),
              ),
              Padding(
                padding: const EdgeInsets.only(bottom: AppSpacing.lg),
                child: KoraButton(
                  label:
                      'Valider le ${_selected.day} ${_frMonthsShort[_selected.month - 1]}',
                  onPressed: () => Navigator.of(context).pop(_selected),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _Header extends StatelessWidget {
  const _Header({required this.eyebrow, required this.title});

  final String eyebrow;
  final String title;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return Padding(
      padding: const EdgeInsets.only(top: AppSpacing.md, bottom: 15),
      child: Row(
        children: <Widget>[
          KoraIconButton(
            icon: Icons.chevron_left_rounded,
            onTap: () => Navigator.of(context).pop(),
          ),
          const SizedBox(width: AppSpacing.md),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              mainAxisSize: MainAxisSize.min,
              children: <Widget>[
                Text(
                  eyebrow.toUpperCase(),
                  style: AppTextStyles.eyebrow(koraColors.textMuted),
                ),
                const SizedBox(height: 3),
                Text(
                  title,
                  style: AppTextStyles.heading1(koraColors.textPrimary),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
