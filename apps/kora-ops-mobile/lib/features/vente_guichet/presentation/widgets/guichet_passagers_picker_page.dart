import 'package:flutter/material.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

/// Choix du nombre de voyageurs — porté de l'écran passager
/// (`passengers_picker_page.dart`) : compteur −/+, note, bouton de
/// confirmation. Écran plein, sans bottom nav ; renvoie le nombre via `pop`.
///
/// Plafond et seuil de groupe : ceux d'OPS Web (`group_booking_settings`,
/// 5 à 53 voyageurs par défaut). L'API OPS ne les publie pas, l'app reprend
/// donc les valeurs par défaut ; le serveur reste juge et refuse un
/// nombre hors bornes avec un message clair au devis.
class GuichetPassagersPickerPage extends StatefulWidget {
  const GuichetPassagersPickerPage({
    required this.selected,
    this.maxPassengers = kGuichetMaxPassengers,
    super.key,
  });

  final int selected;
  final int maxPassengers;

  @override
  State<GuichetPassagersPickerPage> createState() =>
      _GuichetPassagersPickerPageState();
}

/// Plafond d'une vente, comme `group_booking_settings.maximum_passengers`.
const int kGuichetMaxPassengers = 53;

/// À partir de ce nombre, la vente est un achat groupé (OPS Web).
const int kGuichetGroupMinimumPassengers = 5;

class _GuichetPassagersPickerPageState
    extends State<GuichetPassagersPickerPage> {
  late int _count = widget.selected.clamp(1, widget.maxPassengers);

  void _change(int delta) => setState(() => _count += delta);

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
              const _Header(
                eyebrow: 'Vente guichet',
                title: 'Combien de voyageurs ?',
              ),
              Expanded(
                child: ListView(
                  padding: EdgeInsets.zero,
                  children: <Widget>[
                    KoraCard(
                      child: Row(
                        children: <Widget>[
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              mainAxisSize: MainAxisSize.min,
                              children: <Widget>[
                                Text(
                                  'Voyageurs',
                                  style: AppTextStyles.titleMedium(
                                    koraColors.textPrimary,
                                  ),
                                ),
                                const SizedBox(height: 3),
                                Text(
                                  'De 1 à ${widget.maxPassengers} par vente',
                                  style: AppTextStyles.body(
                                    koraColors.textMuted,
                                  ),
                                ),
                              ],
                            ),
                          ),
                          _Stepper(
                            count: _count,
                            onDecrement: _count > 1 ? () => _change(-1) : null,
                            onIncrement: _count < widget.maxPassengers
                                ? () => _change(1)
                                : null,
                          ),
                        ],
                      ),
                    ),
                    const SizedBox(height: AppSpacing.md),
                    KoraCard(
                      variant: KoraCardVariant.mist,
                      child: Text(
                        'Un billet est émis par voyageur. Vous choisirez '
                        'autant de sièges que de voyageurs sur le plan du bus.',
                        style: AppTextStyles.body(koraColors.textMuted),
                      ),
                    ),
                    if (_count >= kGuichetGroupMinimumPassengers) ...<Widget>[
                      const SizedBox(height: AppSpacing.md),
                      KoraCard(
                        variant: KoraCardVariant.mist,
                        child: Text(
                          'Vente groupée : la remise groupe réglée par '
                          'l’exploitation s’applique d’office dès que le '
                          'seuil est atteint. Son montant apparaît au '
                          'détail du prix, avant l’encaissement.',
                          style: AppTextStyles.body(koraColors.textMuted),
                        ),
                      ),
                    ],
                    const SizedBox(height: AppSpacing.lg),
                  ],
                ),
              ),
              Padding(
                padding: const EdgeInsets.only(bottom: AppSpacing.lg),
                child: KoraButton(
                  label: _count == 1
                      ? 'Valider 1 voyageur'
                      : 'Valider $_count voyageurs',
                  onPressed: () => Navigator.of(context).pop(_count),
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

class _Stepper extends StatelessWidget {
  const _Stepper({
    required this.count,
    required this.onDecrement,
    required this.onIncrement,
  });

  final int count;
  final VoidCallback? onDecrement;
  final VoidCallback? onIncrement;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return Row(
      mainAxisSize: MainAxisSize.min,
      children: <Widget>[
        Opacity(
          opacity: onDecrement == null ? 0.35 : 1,
          child: KoraIconButton(
            icon: Icons.remove_rounded,
            onTap: onDecrement,
            size: 38,
          ),
        ),
        SizedBox(
          width: 44,
          child: Text(
            '$count',
            textAlign: TextAlign.center,
            style: TextStyle(
              fontSize: 20,
              fontWeight: FontWeight.w900,
              color: koraColors.textPrimary,
            ),
          ),
        ),
        Opacity(
          opacity: onIncrement == null ? 0.35 : 1,
          child: KoraIconButton(
            icon: Icons.add_rounded,
            onTap: onIncrement,
            size: 38,
          ),
        ),
      ],
    );
  }
}
