import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../domain/entities/onboard_segment.dart';
import '../cubit/onboard_sale_cubit.dart';
import '../pages/vente_bord_page.dart';
import 'vente_stop_picker.dart';

/// Première étape : d'où à où, à la manière de l'accueil passager.
///
/// Deux champs de trajet dans une carte blanche — Montée, Descente — qui
/// ouvrent chacun le sélecteur d'arrêt plein écran (`VenteStopPicker`),
/// comme « D'où partez-vous ? » ouvre le choix de ville côté passager.
/// Libellés revus pour le métier : on ne cherche pas une ville, on fixe la
/// montée et la descente d'un voyageur sur le départ en cours.
///
/// Les arrêts proposés sont ceux que **le serveur** déclare encore
/// desservis : le terminal ne déduit rien de l'heure ni du statut du
/// départ.
///
/// Fichier dans le monde visuel du design-system (composants partagés) : il
/// n'importe donc que le thème partagé, jamais celui de l'app convoyeur.
class VenteSegmentView extends StatelessWidget {
  const VenteSegmentView({super.key});

  Future<void> _pickOrigin(BuildContext context) async {
    final OnboardSaleCubit cubit = context.read<OnboardSaleCubit>();
    final OnboardSaleState state = cubit.state;
    final OnboardStop? chosen = await Navigator.of(context).push<OnboardStop>(
      MaterialPageRoute<OnboardStop>(
        builder: (_) => VenteStopPicker(
          eyebrow: 'Vente à bord',
          title: 'Où monte le voyageur ?',
          stops: state.window.boardableStops,
          selected: state.origin,
        ),
      ),
    );
    if (chosen != null) cubit.chooseOrigin(chosen);
  }

  Future<void> _pickDestination(BuildContext context) async {
    final OnboardSaleCubit cubit = context.read<OnboardSaleCubit>();
    final OnboardSaleState state = cubit.state;
    final OnboardStop? origin = state.origin;
    if (origin == null) return;

    final OnboardStop? chosen = await Navigator.of(context).push<OnboardStop>(
      MaterialPageRoute<OnboardStop>(
        builder: (_) => VenteStopPicker(
          eyebrow: 'Vente à bord',
          title: 'Jusqu’où voyage-t-il ?',
          stops: state.window.destinationsAfter(origin),
          selected: state.destination,
        ),
      ),
    );
    if (chosen != null) cubit.chooseDestination(chosen);
  }

  @override
  Widget build(BuildContext context) {
    final OnboardSaleCubit cubit = context.read<OnboardSaleCubit>();
    final OnboardSaleState state = context.watch<OnboardSaleCubit>().state;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: <Widget>[
        if (state.errorMessage != null)
          VenteErrorNote(message: state.errorMessage!),
        Expanded(
          child: ListView(
            padding: const EdgeInsets.only(bottom: AppSpacing.md),
            children: <Widget>[
              _RouteFields(
                origin: state.origin,
                destination: state.destination,
                onOriginTap: () => _pickOrigin(context),
                // La descente ne s'ouvre qu'une fois la montée fixée : on ne
                // descend pas avant d'être monté.
                onDestinationTap: state.origin == null
                    ? null
                    : () => _pickDestination(context),
              ),
              const SizedBox(height: AppSpacing.md),
              _SeatCountCard(
                count: state.seatCount,
                onChanged: cubit.setSeatCount,
              ),
            ],
          ),
        ),
        KoraButton(
          label: 'Voir les places',
          icon: Icons.event_seat_outlined,
          // Désactivé tant que le segment n'est pas cohérent : on ne
          // demande pas au serveur un trajet qui n'existe pas.
          onPressed: state.hasSegment && !state.isBusy ? cubit.loadSeats : null,
        ),
      ],
    );
  }
}

/// La carte blanche à deux champs de trajet — transposée de `_RouteFields`
/// de l'accueil passager. Pas de bouton d'inversion : l'ordre montée →
/// descente a un sens, on ne l'intervertit pas.
class _RouteFields extends StatelessWidget {
  const _RouteFields({
    required this.origin,
    required this.destination,
    required this.onOriginTap,
    required this.onDestinationTap,
  });

  final OnboardStop? origin;
  final OnboardStop? destination;
  final VoidCallback onOriginTap;
  final VoidCallback? onDestinationTap;

  @override
  Widget build(BuildContext context) {
    return Container(
      margin: const EdgeInsets.symmetric(horizontal: 2),
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(19),
        boxShadow: <BoxShadow>[
          BoxShadow(
            color: AppColors.kora.withValues(alpha: 0.13),
            offset: const Offset(0, 18),
            blurRadius: 42,
          ),
        ],
      ),
      child: Padding(
        padding: const EdgeInsets.fromLTRB(15, 10, 15, 10),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: <Widget>[
            _RouteField(
              label: 'Montée',
              value: origin?.name,
              placeholder: 'Choisir l’arrêt',
              dotColor: AppColors.kora,
              onTap: onOriginTap,
            ),
            const Divider(height: 1, thickness: 1, color: AppColors.lineLight),
            _RouteField(
              label: 'Descente',
              value: destination?.name,
              placeholder: origin == null
                  ? 'Choisir d’abord la montée'
                  : 'Choisir l’arrêt',
              dotColor: AppColors.gold,
              onTap: onDestinationTap,
            ),
          ],
        ),
      ),
    );
  }
}

/// Carte blanche « nombre de places » : un billet par place, comme au
/// guichet. Un pas de ± borné entre 1 et 6.
class _SeatCountCard extends StatelessWidget {
  const _SeatCountCard({required this.count, required this.onChanged});

  final int count;
  final ValueChanged<int> onChanged;

  static const int _min = 1;
  static const int _max = 6;

  @override
  Widget build(BuildContext context) {
    return Container(
      margin: const EdgeInsets.symmetric(horizontal: 2),
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(19),
        boxShadow: <BoxShadow>[
          BoxShadow(
            color: AppColors.kora.withValues(alpha: 0.13),
            offset: const Offset(0, 18),
            blurRadius: 42,
          ),
        ],
      ),
      child: Padding(
        padding: const EdgeInsets.fromLTRB(15, 12, 12, 12),
        child: Row(
          children: <Widget>[
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: <Widget>[
                  const Text(
                    'NOMBRE DE PLACES',
                    style: TextStyle(
                      color: AppColors.mutedLight,
                      fontSize: 9,
                      letterSpacing: 0.81,
                    ),
                  ),
                  const SizedBox(height: 2),
                  Text(
                    count > 1 ? '$count billets' : '$count billet',
                    style: const TextStyle(
                      color: AppColors.kora,
                      fontSize: 14,
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                ],
              ),
            ),
            _StepButton(
              icon: Icons.remove_rounded,
              enabled: count > _min,
              onTap: () => onChanged(count - 1),
            ),
            SizedBox(
              width: 34,
              child: Text(
                '$count',
                textAlign: TextAlign.center,
                style: const TextStyle(
                  color: AppColors.kora,
                  fontSize: 18,
                  fontWeight: FontWeight.w900,
                ),
              ),
            ),
            _StepButton(
              icon: Icons.add_rounded,
              enabled: count < _max,
              onTap: () => onChanged(count + 1),
            ),
          ],
        ),
      ),
    );
  }
}

class _StepButton extends StatelessWidget {
  const _StepButton({
    required this.icon,
    required this.enabled,
    required this.onTap,
  });

  final IconData icon;
  final bool enabled;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    return InkWell(
      onTap: enabled ? onTap : null,
      borderRadius: BorderRadius.circular(999),
      child: Opacity(
        opacity: enabled ? 1 : 0.35,
        child: Container(
          width: 38,
          height: 38,
          decoration: BoxDecoration(
            shape: BoxShape.circle,
            color: AppColors.kora.withValues(alpha: 0.06),
            border: Border.all(color: AppColors.lineLight),
          ),
          child: Icon(icon, size: 20, color: AppColors.kora),
        ),
      ),
    );
  }
}

class _RouteField extends StatelessWidget {
  const _RouteField({
    required this.label,
    required this.value,
    required this.placeholder,
    required this.dotColor,
    required this.onTap,
  });

  final String label;
  final String? value;
  final String placeholder;
  final Color dotColor;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final bool hasValue = value != null;

    return InkWell(
      onTap: onTap,
      child: Opacity(
        opacity: onTap == null ? 0.55 : 1,
        child: SizedBox(
          height: 55,
          child: Row(
            children: <Widget>[
              Container(
                width: 11,
                height: 11,
                decoration: BoxDecoration(
                  shape: BoxShape.circle,
                  border: Border.all(color: dotColor, width: 3),
                ),
              ),
              const SizedBox(width: AppSpacing.md),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: <Widget>[
                    Text(
                      label.toUpperCase(),
                      style: const TextStyle(
                        color: AppColors.mutedLight,
                        fontSize: 9,
                        letterSpacing: 0.81,
                      ),
                    ),
                    const SizedBox(height: 2),
                    Text(
                      value ?? placeholder,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: TextStyle(
                        color: hasValue ? AppColors.kora : AppColors.mutedLight,
                        fontSize: 14,
                        fontWeight: FontWeight.w800,
                      ),
                    ),
                  ],
                ),
              ),
              const Icon(
                Icons.chevron_right_rounded,
                size: 20,
                color: AppColors.mutedLight,
              ),
            ],
          ),
        ),
      ),
    );
  }
}
