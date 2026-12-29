import 'package:flutter/material.dart';

import '../../colors/app_colors.dart';
import '../../colors/kora_colors.dart';
import '../../dimens/app_dimens.dart';
import '../../icons/kora_vehicle_icon.dart';
import '../kora_button.dart';
import '../kora_tag.dart';
import 'seats_badge.dart';

/// Carte de départ (résultats de recherche Bus) — équivalent `.trip-card`
/// du prototype (`docs/maquettes/kora-app-passenger/css/style.css`,
/// L547-558 ; markup `tripCard(...)` dans `js/app.js`, L273-282) : badge
/// véhicule + places à gauche/droite en haut, heures de départ/arrivée
/// avec ligne de trajet au centre, services + prix garanti en bas.
///
/// **La carte suit le thème** : blanche en clair, bleu marine en sombre.
/// Le prototype ne définit aucune règle `.dark-mode` pour `.trip-card`
/// (ses 6 règles sombres ne touchent que le fond d'écran et les titres
/// d'en-tête), mais une carte blanche sur un fond navy éblouit dans une
/// liste entière de résultats — d'où le passage aux couleurs
/// contextuelles du thème (`koraColors.*`).
///
/// [TicketView] et [ConnectionResultCard], eux, restent blancs : un
/// billet et une correspondance sont des documents, pas des éléments de
/// liste.
///
/// Exemple d'utilisation :
/// ```dart
/// DepartureCard(
///   departureTime: '07:30',
///   arrivalTime: '17:15',
///   origin: 'Cotonou',
///   destination: 'Malanville',
///   duration: '≈ 9 h 45',
///   price: '12 500 FCFA',
///   seatsAvailable: 12,
///   onTap: () {},
/// )
/// ```
class DepartureCard extends StatelessWidget {
  const DepartureCard({
    super.key,
    required this.departureTime,
    required this.arrivalTime,
    required this.origin,
    required this.destination,
    required this.duration,
    required this.price,
    this.vehicleLabel = 'KORA Confort',
    this.directionLabel,
    this.dateLabel,
    this.servicesLabel = 'Wi-Fi · Climatisation · USB',
    this.seatsAvailable,
    this.seatsTotal,
    this.isSoldOut = false,
    this.isSelected = false,
    this.onTap,
    this.actionLabel,
  });

  final String departureTime;
  final String arrivalTime;
  final String origin;
  final String destination;

  /// Durée affichée au-dessus de la ligne de trajet (ex: `'≈ 9 h 45'`).
  /// Texte libre (pas de calcul de durée ici), comme [departureTime].
  final String duration;
  final String price;

  /// Type de véhicule affiché dans le badge (ex: `'KORA Confort'`).
  final String vehicleLabel;

  /// Le sens du trajet (`'Aller'`, `'Retour'`), posé après le badge du
  /// véhicule. `null` sur un aller simple : il n'y a alors rien à
  /// distinguer, et un badge « Aller » solitaire ferait chercher un
  /// retour qui n'existe pas.
  final String? directionLabel;

  /// Le jour du départ, sous la ligne de trajet. `null` quand l'écran
  /// l'annonce déjà en surtitre — la liste d'un aller simple porte sa
  /// date en en-tête, la répéter sur chaque carte ne dit rien de plus.
  final String? dateLabel;

  /// Équivalent `.trip-foot .tiny.muted` (`'Wi-Fi · Climatisation · USB'`
  /// par défaut dans le prototype).
  final String servicesLabel;

  /// `null` si non applicable (ex: Ride à la demande, pas de quota de places).
  final int? seatsAvailable;

  /// Capacité du véhicule, qui donne son sens à [seatsAvailable] : « 12
  /// places » n'est rassurant que rapporté à un total. Sans elle le badge
  /// reste affiché mais neutre — voir [KoraSeatsBadge].
  final int? seatsTotal;

  /// Segment complet — équivalent `.trip-card.sold-out` (opacité réduite,
  /// interaction désactivée, badge "Complet"). CSS de référence :
  /// `js/app.js`, écran `results`, L539-543.
  final bool isSoldOut;
  final bool isSelected;
  final VoidCallback? onTap;

  /// Libellé d'un bouton d'action explicite en pied de carte (ex:
  /// `'Acheter le billet'`). `null` : pas de bouton, seul le tap sur la
  /// carte agit — c'est le comportement par défaut, conservé partout où la
  /// carte servait déjà (sélection d'un retour, récapitulatif).
  ///
  /// Le bouton déclenche la **même** action que [onTap] : il ne fait que la
  /// rendre visible. Les clients ne voyaient pas où appuyer sur une carte
  /// pourtant entièrement cliquable — le bouton lève le doute.
  ///
  /// Jamais affiché sur un départ complet ([isSoldOut]) : il n'y a rien à
  /// acheter.
  final String? actionLabel;

  @override
  Widget build(BuildContext context) {
    final koraColors = context.koraColors;

    final card = Container(
      padding: const EdgeInsets.all(AppSpacing.lg),
      decoration: BoxDecoration(
        color: koraColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.lg),
        border: isSelected
            ? Border.all(color: AppColors.gold, width: 1.5)
            : null,
        boxShadow: isSelected
            ? [
                BoxShadow(
                  color: AppColors.gold.withValues(alpha: 0.12),
                  blurRadius: 0,
                  spreadRadius: 2,
                ),
              ]
            : AppShadows.card,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: [
          _Head(
            vehicleLabel: vehicleLabel,
            directionLabel: directionLabel,
            seatsAvailable: seatsAvailable,
            seatsTotal: seatsTotal,
            isSoldOut: isSoldOut,
          ),
          const SizedBox(height: AppSpacing.lg),
          _Route(
            departureTime: departureTime,
            arrivalTime: arrivalTime,
            origin: origin,
            destination: destination,
            duration: duration,
            dateLabel: dateLabel,
          ),
          const SizedBox(height: AppSpacing.lg),
          _Foot(
            servicesLabel: servicesLabel,
            price: price,
            isSoldOut: isSoldOut,
          ),
          if (actionLabel != null && !isSoldOut) ...[
            const SizedBox(height: AppSpacing.lg),
            KoraButton(label: actionLabel!, onPressed: onTap),
          ],
        ],
      ),
    );

    // `.sold-out { opacity: .68; cursor: not-allowed }` — carte grisée,
    // non cliquable, quel que soit le onTap fourni par l'appelant.
    if (isSoldOut) {
      return Opacity(opacity: 0.68, child: card);
    }

    return Material(
      color: Colors.transparent,
      borderRadius: BorderRadius.circular(AppRadius.lg),
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(AppRadius.lg),
        child: card,
      ),
    );
  }
}

/// `.trip-head` : badge véhicule (icône bus + libellé) à gauche, places
/// restantes ou badge "Complet" à droite.
class _Head extends StatelessWidget {
  const _Head({
    required this.vehicleLabel,
    required this.directionLabel,
    required this.seatsAvailable,
    required this.seatsTotal,
    required this.isSoldOut,
  });

  final String vehicleLabel;
  final String? directionLabel;
  final int? seatsAvailable;
  final int? seatsTotal;
  final bool isSoldOut;

  @override
  Widget build(BuildContext context) {
    final directionLabel = this.directionLabel;

    return Row(
      mainAxisAlignment: MainAxisAlignment.spaceBetween,
      children: [
        // Les badges de gauche vont ensemble dans leur propre rangée :
        // `spaceBetween` répartirait sinon le sens, le véhicule et les
        // places sur toute la largeur, et le véhicule finirait au milieu.
        Flexible(
          child: Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              // Sold-out : le badge perd son icône et devient "outline" —
              // reprise littérale du markup sold-out du prototype
              // (`js/app.js`, L540), qui n'inclut pas `trip-mode-icon`
              // dans ce cas précis.
              Flexible(
                child: KoraTag(
                  label: vehicleLabel,
                  variant: isSoldOut
                      ? KoraTagVariant.outline
                      : KoraTagVariant.gold,
                  leading: isSoldOut
                      ? null
                      : KoraVehicleIcon(
                          type: KoraVehicleType.bus,
                          size: 19,
                          // Le SVG a des traits blancs en dur (fond
                          // navy/digital habituel) ; ici le badge est doré
                          // donc le texte est navy (`--kora`) — on
                          // reteinte l'icône pour matcher
                          // `.trip-mode-icon svg { stroke: currentColor }`.
                          colorFilter: ColorFilter.mode(
                            _titleColor(context),
                            BlendMode.srcIn,
                          ),
                        ),
                ),
              ),
              // Le sens vient après le véhicule : c'est le bus qu'on
              // identifie d'abord, le sens qui le qualifie ensuite.
              if (directionLabel != null) ...[
                const SizedBox(width: 6),
                KoraTag(label: directionLabel, variant: KoraTagVariant.navy),
              ],
            ],
          ),
        ),
        const SizedBox(width: AppSpacing.sm),
        if (isSoldOut)
          const KoraTag(label: 'Complet', variant: KoraTagVariant.danger)
        else if (seatsAvailable != null)
          // Un simple texte gris se lisait à la même vitesse quel que soit
          // le remplissage ; le badge coloré fait remonter les départs qui
          // pressent sans qu'on ait à lire le chiffre.
          KoraSeatsBadge(available: seatsAvailable!, total: seatsTotal ?? 0),
      ],
    );
  }
}

/// `.trip-route` : heure + ville de départ, ligne de trajet + durée,
/// heure + ville d'arrivée.
class _Route extends StatelessWidget {
  const _Route({
    required this.departureTime,
    required this.arrivalTime,
    required this.origin,
    required this.destination,
    required this.duration,
    required this.dateLabel,
  });

  final String departureTime;
  final String arrivalTime;
  final String origin;
  final String destination;
  final String duration;
  final String? dateLabel;

  @override
  Widget build(BuildContext context) {
    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        _TimePoint(time: departureTime, city: origin, alignEnd: false),
        const SizedBox(width: AppSpacing.md),
        Expanded(
          child: _RouteLine(duration: duration, dateLabel: dateLabel),
        ),
        const SizedBox(width: AppSpacing.md),
        _TimePoint(time: arrivalTime, city: destination, alignEnd: true),
      ],
    );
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
    final crossAxis = alignEnd
        ? CrossAxisAlignment.end
        : CrossAxisAlignment.start;
    final textAlign = alignEnd ? TextAlign.right : TextAlign.left;

    return Column(
      crossAxisAlignment: crossAxis,
      mainAxisSize: MainAxisSize.min,
      children: [
        Text(
          time,
          textAlign: textAlign,
          style: TextStyle(
            color: _titleColor(context),
            fontSize: 18,
            fontWeight: FontWeight.w900,
          ),
        ),
        const SizedBox(height: 2),
        Text(
          city,
          textAlign: textAlign,
          style: TextStyle(color: context.koraColors.textMuted, fontSize: 9),
        ),
      ],
    );
  }
}

/// Ligne pointant de l'origine (point navy) vers la destination (point
/// doré), avec la durée centrée au-dessus — `.route-line`.
class _RouteLine extends StatelessWidget {
  const _RouteLine({required this.duration, this.dateLabel});

  final String duration;

  /// Voir [DepartureCard.dateLabel] : le jour du départ, sous le trait.
  final String? dateLabel;

  @override
  Widget build(BuildContext context) {
    return Column(
      mainAxisSize: MainAxisSize.min,
      children: [
        Text(
          duration,
          textAlign: TextAlign.center,
          style: TextStyle(color: context.koraColors.textMuted, fontSize: 9),
        ),
        const SizedBox(height: 6),
        Row(
          children: [
            _RouteDot(color: _titleColor(context)),
            Expanded(
              child: Container(height: 2, color: context.koraColors.line),
            ),
            const _RouteDot(color: AppColors.gold),
          ],
        ),
        // Sur un aller-retour, les deux sens se lisent l'un sous l'autre :
        // sans le jour, il ne reste que l'heure pour les distinguer.
        if (dateLabel != null) ...[
          const SizedBox(height: 6),
          Text(
            dateLabel!,
            textAlign: TextAlign.center,
            style: TextStyle(
              color: context.koraColors.textMuted,
              fontSize: 9,
              fontWeight: FontWeight.w700,
            ),
          ),
        ],
      ],
    );
  }
}

/// Point plein de 10px (`.route-line::before/::after`, `width/height:
/// 10px`) — pas un anneau : les deux extrémités sont des disques pleins.
class _RouteDot extends StatelessWidget {
  const _RouteDot({required this.color});

  final Color color;

  @override
  Widget build(BuildContext context) {
    return Container(
      width: 10,
      height: 10,
      decoration: BoxDecoration(shape: BoxShape.circle, color: color),
    );
  }
}

/// `.trip-foot` : services inclus + prix garanti, ou message
/// d'indisponibilité pour un segment complet.
class _Foot extends StatelessWidget {
  const _Foot({
    required this.servicesLabel,
    required this.price,
    required this.isSoldOut,
  });

  final String servicesLabel;
  final String price;
  final bool isSoldOut;

  @override
  Widget build(BuildContext context) {
    if (isSoldOut) {
      return Row(
        mainAxisAlignment: MainAxisAlignment.spaceBetween,
        children: [
          Expanded(
            child: Text(
              'Aucune place sur ce segment',
              style: TextStyle(
                color: context.koraColors.textMuted,
                fontSize: 10,
              ),
            ),
          ),
          Text(
            'Indisponible',
            style: TextStyle(
              color: _titleColor(context),
              fontSize: 11,
              fontWeight: FontWeight.w800,
            ),
          ),
        ],
      );
    }

    return Row(
      mainAxisAlignment: MainAxisAlignment.spaceBetween,
      crossAxisAlignment: CrossAxisAlignment.end,
      children: [
        Expanded(
          child: Text(
            servicesLabel,
            style: TextStyle(color: context.koraColors.textMuted, fontSize: 10),
          ),
        ),
        Column(
          crossAxisAlignment: CrossAxisAlignment.end,
          children: [
            Text(
              'Prix final garanti',
              style: TextStyle(
                color: context.koraColors.textMuted,
                fontSize: 9,
              ),
            ),
            Text(
              price,
              style: TextStyle(
                color: _titleColor(context),
                fontSize: 15,
                fontWeight: FontWeight.w900,
              ),
            ),
          ],
        ),
      ],
    );
  }
}

/// Couleur des textes forts de la carte : le bleu KORA du prototype en
/// thème clair, le blanc du thème sombre une fois la carte passée en navy
/// — un bleu marine sur bleu marine ne se lirait pas.
Color _titleColor(BuildContext context) =>
    Theme.of(context).brightness == Brightness.dark
    ? context.koraColors.textPrimary
    : AppColors.kora;
