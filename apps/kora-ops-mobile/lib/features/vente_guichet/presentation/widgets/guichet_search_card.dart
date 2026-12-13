import 'package:flutter/material.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../domain/entities/guichet_catalog.dart';

/// Carte de recherche du guichet, sur l'accueil du convoyeur — **réplique
/// fidèle** de la carte de recherche de l'accueil passager
/// (`home_search_card.dart`) : bandeau bleu « Où souhaitez-vous voyager ? »,
/// champs Départ / Arrivée avec bouton d'inversion, ligne Date / Voyageurs,
/// puis le bouton de recherche.
///
/// Purement présentationnelle (aucun Bloc, aucune navigation) : elle reçoit
/// les valeurs affichées et remonte les intentions via ses callbacks. Les
/// seules différences avec l'app passager sont mécaniques : entités guichet
/// (`GuichetCity`) au lieu de `City`, libellés français en dur (l'app
/// convoyeur n'a pas de l10n) et formatage de date local.
class GuichetSearchCard extends StatelessWidget {
  const GuichetSearchCard({
    super.key,
    required this.origin,
    required this.destination,
    required this.date,
    required this.passengers,
    required this.onOriginTap,
    required this.onDestinationTap,
    required this.onSwapTap,
    required this.onDateTap,
    required this.onPassengersTap,
    required this.onSearch,
    this.roundTrip = false,
    this.returnDate,
    this.onTripTypeChanged,
    this.onReturnDateTap,
  });

  final GuichetCity? origin;
  final GuichetCity? destination;
  final DateTime? date;
  final int passengers;

  final VoidCallback onOriginTap;
  final VoidCallback onDestinationTap;
  final VoidCallback onSwapTap;
  final VoidCallback onDateTap;
  final VoidCallback onPassengersTap;

  /// `null` désactive le bouton — trajet incomplet ou identique.
  final VoidCallback? onSearch;

  /// Aller-retour : une tuile « Retour » s'ajoute à côté de la date.
  final bool roundTrip;
  final DateTime? returnDate;

  /// `null` masque le choix aller simple / aller-retour.
  final ValueChanged<bool>? onTripTypeChanged;
  final VoidCallback? onReturnDateTap;

  @override
  Widget build(BuildContext context) {
    return Column(
      mainAxisSize: MainAxisSize.min,
      children: <Widget>[
        const _SearchCardLabel(),
        // Le bandeau bleu déborde de 12px sous la carte blanche : on remonte
        // tout ce qui suit d'autant (cf. app passager).
        Transform.translate(
          offset: const Offset(0, -12),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: <Widget>[
              // La carte de trajet doit recouvrir la bande Date/Voyageurs
              // (son ombre se projette dessus). `verticalDirection: up` pose
              // les enfants du bas vers le haut : la bande, écrite en
              // premier, se retrouve en dessous tout en étant peinte avant,
              // et la carte de trajet la recouvre.
              Column(
                mainAxisSize: MainAxisSize.min,
                verticalDirection: VerticalDirection.up,
                children: <Widget>[
                  _SearchMeta(
                    date: date,
                    passengers: passengers,
                    onDateTap: onDateTap,
                    onPassengersTap: onPassengersTap,
                    roundTrip: roundTrip,
                    returnDate: returnDate,
                    onReturnDateTap: onReturnDateTap,
                  ),
                  _RouteFields(
                    origin: origin,
                    destination: destination,
                    onOriginTap: onOriginTap,
                    onDestinationTap: onDestinationTap,
                    onSwapTap: onSwapTap,
                  ),
                ],
              ),
              if (onTripTypeChanged case final ValueChanged<bool> onChanged)
                Padding(
                  padding: const EdgeInsets.only(top: 10),
                  child: _TripTypeToggle(
                    roundTrip: roundTrip,
                    onChanged: onChanged,
                  ),
                ),
              const SizedBox(height: 10),
              KoraButton(label: 'Rechercher les départs', onPressed: onSearch),
            ],
          ),
        ),
      ],
    );
  }
}

/// Aller simple / aller-retour : deux pastilles, celle retenue en bleu.
class _TripTypeToggle extends StatelessWidget {
  const _TripTypeToggle({required this.roundTrip, required this.onChanged});

  final bool roundTrip;
  final ValueChanged<bool> onChanged;

  @override
  Widget build(BuildContext context) {
    return Row(
      children: <Widget>[
        Expanded(
          child: _TripTypeChip(
            label: 'Aller simple',
            icon: Icons.arrow_forward_rounded,
            selected: !roundTrip,
            onTap: () => onChanged(false),
          ),
        ),
        const SizedBox(width: AppSpacing.sm),
        Expanded(
          child: _TripTypeChip(
            label: 'Aller-retour',
            icon: Icons.swap_horiz_rounded,
            selected: roundTrip,
            onTap: () => onChanged(true),
          ),
        ),
      ],
    );
  }
}

class _TripTypeChip extends StatelessWidget {
  const _TripTypeChip({
    required this.label,
    required this.icon,
    required this.selected,
    required this.onTap,
  });

  final String label;
  final IconData icon;
  final bool selected;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final Color foreground = selected ? AppColors.white : AppColors.kora;

    return Semantics(
      button: true,
      selected: selected,
      child: Material(
        color: selected ? AppColors.kora : AppColors.white,
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(12),
          side: BorderSide(
            color: selected ? AppColors.kora : AppColors.lineLight,
          ),
        ),
        child: InkWell(
          onTap: onTap,
          customBorder: RoundedRectangleBorder(
            borderRadius: BorderRadius.circular(12),
          ),
          child: SizedBox(
            height: 40,
            child: Row(
              mainAxisAlignment: MainAxisAlignment.center,
              children: <Widget>[
                Icon(icon, size: 16, color: foreground),
                const SizedBox(width: 6),
                Text(
                  label,
                  style: TextStyle(
                    color: foreground,
                    fontSize: 12,
                    fontWeight: FontWeight.w800,
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// Teinte d'ombre pour un `box-shadow` bleu KORA translucide.
Color _shadowColor(BuildContext context, double alpha) {
  return Theme.of(context).brightness == Brightness.dark
      ? Colors.black.withValues(alpha: (alpha * 3).clamp(0.0, 0.5))
      : AppColors.kora.withValues(alpha: alpha);
}

/// Bandeau dégradé bleu, coins arrondis en haut seulement, un peu plus
/// étroit que la carte blanche.
class _SearchCardLabel extends StatelessWidget {
  const _SearchCardLabel();

  @override
  Widget build(BuildContext context) {
    return Container(
      margin: const EdgeInsets.symmetric(horizontal: 10),
      padding: const EdgeInsets.fromLTRB(14, 14, 14, 22),
      decoration: BoxDecoration(
        gradient: const LinearGradient(
          colors: <Color>[AppColors.digital, Color(0xFF0069D7)],
        ),
        borderRadius: const BorderRadius.vertical(top: Radius.circular(18)),
        boxShadow: <BoxShadow>[
          BoxShadow(
            color: AppColors.digital.withValues(alpha: 0.22),
            offset: const Offset(0, 12),
            blurRadius: 30,
          ),
        ],
      ),
      child: Row(
        mainAxisAlignment: MainAxisAlignment.spaceBetween,
        children: <Widget>[
          const Flexible(
            child: Text(
              'Où souhaitez-vous voyager ?',
              style: TextStyle(
                color: AppColors.white,
                fontSize: 12,
                fontWeight: FontWeight.w800,
              ),
            ),
          ),
          Text(
            'KORA GUICHET',
            style: TextStyle(
              color: AppColors.white.withValues(alpha: 0.68),
              fontSize: 9,
              fontWeight: FontWeight.w800,
              letterSpacing: 0.9,
            ),
          ),
        ],
      ),
    );
  }
}

/// Carte blanche portant les deux champs de trajet et le bouton d'inversion.
class _RouteFields extends StatelessWidget {
  const _RouteFields({
    required this.origin,
    required this.destination,
    required this.onOriginTap,
    required this.onDestinationTap,
    required this.onSwapTap,
  });

  final GuichetCity? origin;
  final GuichetCity? destination;
  final VoidCallback onOriginTap;
  final VoidCallback onDestinationTap;
  final VoidCallback onSwapTap;

  @override
  Widget build(BuildContext context) {
    return Container(
      margin: const EdgeInsets.symmetric(horizontal: 2),
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(19),
        boxShadow: <BoxShadow>[
          BoxShadow(
            color: _shadowColor(context, 0.13),
            offset: const Offset(0, 18),
            blurRadius: 42,
          ),
        ],
      ),
      child: Stack(
        children: <Widget>[
          Padding(
            padding: const EdgeInsets.fromLTRB(15, 10, 44, 10),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: <Widget>[
                _RouteField(
                  label: 'Départ',
                  value: origin?.name,
                  placeholder: 'Choisir la ville',
                  dotColor: AppColors.kora,
                  onTap: onOriginTap,
                ),
                const Divider(
                  height: 1,
                  thickness: 1,
                  color: AppColors.lineLight,
                ),
                _RouteField(
                  label: 'Arrivée',
                  value: destination?.name,
                  placeholder: 'Choisir la ville',
                  dotColor: AppColors.gold,
                  onTap: onDestinationTap,
                ),
              ],
            ),
          ),
          Positioned.fill(
            child: Align(
              alignment: Alignment.centerRight,
              child: Padding(
                padding: const EdgeInsets.only(right: 9),
                child: _SwapButton(onTap: onSwapTap),
              ),
            ),
          ),
        ],
      ),
    );
  }
}

/// Pastille de couleur, libellé en petites capitales, valeur en gras.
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
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final bool hasValue = value != null;

    return InkWell(
      onTap: onTap,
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
          ],
        ),
      ),
    );
  }
}

/// Rond doré qui intervertit départ et arrivée.
class _SwapButton extends StatelessWidget {
  const _SwapButton({required this.onTap});

  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    return SizedBox(
      width: 35,
      height: 35,
      child: Material(
        color: AppColors.gold,
        shape: const CircleBorder(),
        child: InkWell(
          onTap: onTap,
          customBorder: const CircleBorder(),
          child: const Center(
            child: Icon(
              Icons.swap_vert_rounded,
              size: 19,
              color: AppColors.kora,
            ),
          ),
        ),
      ),
    );
  }
}

/// Les deux tuiles Date / Voyageurs, séparées par un filet d'1px et
/// arrondies en bas seulement.
class _SearchMeta extends StatelessWidget {
  const _SearchMeta({
    required this.date,
    required this.passengers,
    required this.onDateTap,
    required this.onPassengersTap,
    required this.roundTrip,
    required this.returnDate,
    required this.onReturnDateTap,
  });

  final DateTime? date;
  final int passengers;
  final VoidCallback onDateTap;
  final VoidCallback onPassengersTap;
  final bool roundTrip;
  final DateTime? returnDate;
  final VoidCallback? onReturnDateTap;

  @override
  Widget build(BuildContext context) {
    const BorderRadius radius = BorderRadius.vertical(
      bottom: Radius.circular(14),
    );

    return Container(
      margin: const EdgeInsets.only(top: 1, left: 11, right: 11),
      decoration: BoxDecoration(
        color: AppColors.lineLight,
        borderRadius: radius,
        boxShadow: <BoxShadow>[
          BoxShadow(
            color: _shadowColor(context, 0.08),
            offset: const Offset(0, 9),
            blurRadius: 25,
          ),
        ],
      ),
      child: ClipRRect(
        borderRadius: radius,
        child: Row(
          children: <Widget>[
            Expanded(
              child: _MetaTile(
                label: roundTrip ? 'Aller' : 'Date',
                value: date == null ? 'Choisir' : _frDate(date!),
                onTap: onDateTap,
              ),
            ),
            const SizedBox(width: 1),
            if (roundTrip) ...<Widget>[
              Expanded(
                child: _MetaTile(
                  label: 'Retour',
                  value: returnDate == null ? 'Choisir' : _frDate(returnDate!),
                  onTap: onReturnDateTap ?? onDateTap,
                ),
              ),
              const SizedBox(width: 1),
            ],
            Expanded(
              child: _MetaTile(
                label: 'Voyageurs',
                value: passengers <= 1
                    ? '1 voyageur'
                    : roundTrip
                    ? '$passengers voy.'
                    : '$passengers voyageurs',
                onTap: onPassengersTap,
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _MetaTile extends StatelessWidget {
  const _MetaTile({
    required this.label,
    required this.value,
    required this.onTap,
  });

  final String label;
  final String value;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    return Material(
      color: AppColors.white,
      child: InkWell(
        onTap: onTap,
        child: Container(
          constraints: const BoxConstraints(minHeight: 55),
          padding: const EdgeInsets.symmetric(
            horizontal: AppSpacing.md,
            vertical: 9,
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            mainAxisAlignment: MainAxisAlignment.center,
            children: <Widget>[
              Text(
                label.toUpperCase(),
                style: const TextStyle(
                  color: AppColors.mutedLight,
                  fontSize: 8,
                  fontWeight: FontWeight.w800,
                  letterSpacing: 0.64,
                ),
              ),
              const SizedBox(height: 2),
              Text(
                value,
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: const TextStyle(
                  color: AppColors.kora,
                  fontSize: 11,
                  fontWeight: FontWeight.w800,
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

const List<String> _frMonths = <String>[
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

String _frDate(DateTime d) => '${d.day} ${_frMonths[d.month - 1]} ${d.year}';
