import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../../../core/l10n/app_localization.dart';
import '../../../../core/utils/date_formats.dart';
import '../../../../core/utils/title_color.dart';
import '../../domain/entities/colis_parcel.dart';
import 'colis_surface.dart';

/// Un envoi de la liste, tel que `GET parcels` le rend.
///
/// Carte blanche de la maquette d'accueil : pastille d'état, référence
/// à copier, corridor, frise en trois temps, dernière mise à jour et
/// arrivée estimée, puis l'accès au détail. Le marine plein a disparu —
/// posé sur le fond mist de l'onglet, il écrasait le reste de l'écran,
/// là où la maquette garde le marine pour le texte et l'ombre pour le
/// relief.
///
/// **Elle n'affiche que ce qui a une source.** La frise se déduit du
/// `status` du serveur, les villes des hubs, la ligne de `line_name`,
/// l'arrivée de `eta`, la mise à jour de `tracking_updated_at` : chaque
/// bloc absent du dossier disparaît de la carte au lieu d'afficher un
/// tiret. La liste ne joint pas les jalons (`ParcelResource` ne charge
/// `events` qu'au détail) : les heures de chaque étape de la maquette
/// n'y sont donc pas, et la frise dit l'étape sans prétendre l'heure.
class ColisShipmentCard extends StatelessWidget {
  const ColisShipmentCard({
    required this.parcel,
    required this.onDetails,
    super.key,
  });

  final ColisParcel parcel;
  final VoidCallback onDetails;

  Future<void> _copyReference(BuildContext context) async {
    final reference = parcel.reference;
    if (reference == null) return;

    final confirmation = context.l10n.parcelsReferenceCopied;
    await Clipboard.setData(ClipboardData(text: reference));
    if (context.mounted) KoraToaster.show(context, confirmation);
  }

  /// Où en est le colis, en trois temps : déposé au hub, en route,
  /// arrivé. `0` tant que rien n'est déposé.
  ///
  /// Les états du serveur sont plus nombreux que la frise : c'est
  /// voulu. Le voyageur suit un trajet, pas une machine à états — un
  /// colis `paid`, `registered` ou `ready` est au même endroit, au
  /// comptoir de départ.
  int get _reached => switch (parcel.status) {
    'preregistered' => 0,
    'weighed' || 'paid' || 'registered' || 'ready' => 1,
    'assigned' ||
    'loaded' ||
    'in_transit' ||
    'return_pending' ||
    'return_transit' => 2,
    'arrived' ||
    'unloaded' ||
    'available' ||
    'withdrawn' ||
    'return_arrived' ||
    'returned' ||
    'return_handed_over' => 3,
    _ => 0,
  };

  /// Quand le jalon de [kinds] a été observé, s'il l'a été.
  ///
  /// Les jalons ne viennent **que du détail** d'un colis : la liste du
  /// serveur ne charge pas `events`. L'accueil relit donc les premiers
  /// envois en entier (voir `ColisShipmentsCubit`), et les cartes qui
  /// n'ont pas ce détail affichent l'étape sans prétendre l'heure.
  DateTime? _observed(List<String> kinds) {
    for (final kind in kinds) {
      for (final event in parcel.timeline) {
        if (event.kind == kind) return event.observedAt;
      }
    }

    return null;
  }

  /// Le dossier avance encore : ni clos, ni refusé, ni périmé.
  bool get _running =>
      _reached > 0 &&
      !const {
        'cancelled',
        'refused',
        'expired',
        'withdrawn',
        'returned',
        'return_handed_over',
      }.contains(parcel.status);

  /// La frise ne se montre que sur un dossier en cours : un colis
  /// retiré, annulé ou périmé n'a plus de trajet devant lui.
  ///
  /// La liste « Mes envois » la montre comme l'accueil. Elle s'en
  /// passait pour rester compacte, mais on n'y lisait plus où en
  /// était un colis sans ouvrir son détail.
  bool get _showsProgress => _running;

  /// La couleur de l'état : le vert pour ce qui avance, le rouge pour
  /// ce qui s'arrête, le contour pour ce qui attend encore le guichet.
  KoraTagVariant get _tagVariant => switch (parcel.status) {
    'cancelled' ||
    'refused' ||
    'expired' ||
    'incident' => KoraTagVariant.danger,
    'preregistered' => KoraTagVariant.outline,
    'withdrawn' || 'returned' || 'return_handed_over' => KoraTagVariant.success,
    _ when parcel.incidentOpen => KoraTagVariant.danger,
    // Le marine de la marque, et non le bleu digital : c'est la
    // couleur de KORA, et elle tient la carte blanche sans la
    // disputer au doré des étapes franchies.
    _ => KoraTagVariant.navy,
  };

  /// Le dernier jalon observé, à défaut d'un relevé de position.
  ///
  /// Le serveur ne pointe le car qu'une fois le départ affecté et la
  /// session de suivi ouverte : avant cela, `tracking_updated_at`
  /// reste nul, et c'est le dernier jalon du dossier qui dit quand il
  /// a bougé pour la dernière fois.
  DateTime? get _lastObserved =>
      parcel.timeline.isEmpty ? null : parcel.timeline.last.observedAt;

  /// La couleur du point, accordée au texte de la pastille.
  ///
  /// `KoraTag` pose sa couleur de texte directement sur son `Text` :
  /// rien ne la descend au `leading`, et un point qui lirait le style
  /// ambiant sortirait sombre sur une pastille pleine.
  Color _pulseColor(BuildContext context) => switch (_tagVariant) {
    KoraTagVariant.outline => context.koraColors.textPrimary,
    _ => AppColors.white,
  };

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;
    final locale = Localizations.localeOf(context).toString();
    final reference = parcel.reference;
    final line = parcel.lineName;

    return Padding(
      padding: const EdgeInsets.only(bottom: 10),
      child: Material(
        color: koraColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.md),
        child: InkWell(
          onTap: onDetails,
          borderRadius: BorderRadius.circular(AppRadius.md),
          child: Container(
            padding: const EdgeInsets.all(AppSpacing.md),
            decoration: BoxDecoration(
              borderRadius: BorderRadius.circular(AppRadius.md),
              boxShadow: kColisCardShadow,
            ),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              mainAxisSize: MainAxisSize.min,
              children: [
                // Un `Wrap` et non une `Row` : « Délai de retrait
                // dépassé » tient toute la largeur à lui seul, et la
                // référence s'y coupait en « KC-20261204-156… ». Une
                // référence tronquée ne se dicte pas au guichet ; elle
                // descend donc d'une ligne quand les deux ne tiennent
                // pas côte à côte.
                Wrap(
                  alignment: WrapAlignment.spaceBetween,
                  crossAxisAlignment: WrapCrossAlignment.center,
                  spacing: 8,
                  runSpacing: 7,
                  children: [
                    KoraTag(
                      label: l10n.colisState(parcel.status),
                      variant: _tagVariant,
                      // Le point qui bat dit que l'étape est en cours,
                      // là où la pastille seule dit seulement laquelle.
                      // Il s'arrête sur un dossier clos : rien n'y
                      // avance plus, et un point qui bat sur « Retiré »
                      // ferait attendre une suite qui ne vient pas.
                      leading: _running
                          ? _Pulse(color: _pulseColor(context))
                          : null,
                    ),
                    // La référence se dicte au guichet : elle se tient
                    // dans un encart gris, à côté du bouton qui la
                    // copie, plutôt qu'en petit au bord de la carte.
                    _Reference(
                      value: reference ?? l10n.colisNoReferenceYet,
                      onCopy: reference == null
                          ? null
                          : () => _copyReference(context),
                    ),
                  ],
                ),
                const SizedBox(height: 14),
                Row(
                  children: [
                    Container(
                      width: 36,
                      height: 36,
                      alignment: Alignment.center,
                      decoration: BoxDecoration(
                        // `koraTitleColor` et non `AppColors.kora` :
                        // le marine de la marque disparaît sur le fond
                        // navy du thème sombre, où le titre passe au
                        // blanc. Le carré suivait, le car dedans non.
                        color: context.koraTitleColor.withValues(alpha: 0.08),
                        borderRadius: BorderRadius.circular(AppRadius.base),
                      ),
                      child: Icon(
                        Icons.directions_bus_rounded,
                        size: 19,
                        color: context.koraTitleColor,
                      ),
                    ),
                    const SizedBox(width: 10),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Text(
                            [?parcel.origin, ?parcel.destination].join(' → '),
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: TextStyle(
                              color: context.koraTitleColor,
                              fontSize: 14,
                              height: 1.2,
                              fontWeight: FontWeight.w900,
                              letterSpacing: -0.2,
                            ),
                          ),
                          const SizedBox(height: 2),
                          Text(
                            // La ligne quand un départ est affecté ; le
                            // poids retenu sinon, qui est toujours là.
                            line == null
                                ? l10n.colisWeightWithUnit(
                                    (parcel.weightGrams / 1000).toStringAsFixed(
                                      1,
                                    ),
                                  )
                                : l10n.parcelsLine(line),
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: TextStyle(
                              color: koraColors.textMuted,
                              fontSize: 12,
                            ),
                          ),
                        ],
                      ),
                    ),
                  ],
                ),
                if (_showsProgress) ...[
                  const SizedBox(height: 14),
                  _Progress(
                    parcel: parcel,
                    reached: _reached,
                    locale: locale,
                    // L'heure de chaque étape, prise sur les jalons du
                    // dossier : le dépôt au guichet, le départ du car,
                    // l'arrivée au hub.
                    droppedAt: _observed(const [
                      'weighed',
                      'registered',
                      'paid',
                    ]),
                    departedAt: _observed(const [
                      'in_transit',
                      'loaded',
                      'assigned',
                    ]),
                    arrivedAt: _observed(const [
                      'available',
                      'arrived',
                      'unloaded',
                    ]),
                  ),
                ],
                _Moments(
                  parcel: parcel,
                  locale: locale,
                  lastUpdate: parcel.trackingUpdatedAt ?? _lastObserved,
                ),
                const SizedBox(height: 12),
                ColisFlatAction(
                  label: l10n.parcelsDetailsCta,
                  // Le même picto que « Suivre l'acheminement » sur le
                  // reçu : la flèche de la maquette se pose après le
                  // texte, et `ColisFlatAction` la mettrait devant —
                  // « → Détails » se lit à l'envers.
                  icon: Icons.near_me_outlined,
                  height: 42,
                  background: koraColors.background,
                  onTap: onDetails,
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// La référence dans son encart, avec le bouton qui la copie.
class _Reference extends StatelessWidget {
  const _Reference({required this.value, this.onCopy});

  final String value;

  /// `null` tant que le colis n'a pas de référence : il n'y a rien à
  /// copier avant le paiement.
  final VoidCallback? onCopy;

  @override
  Widget build(BuildContext context) {
    final koraColors = context.koraColors;

    return Container(
      padding: EdgeInsets.fromLTRB(8, 3, onCopy == null ? 8 : 2, 3),
      decoration: colisInsetDecoration(context),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Flexible(
            child: Text(
              value,
              maxLines: 1,
              overflow: TextOverflow.fade,
              softWrap: false,
              style: TextStyle(
                color: context.koraTitleColor,
                fontSize: 12,
                fontWeight: FontWeight.w700,
                // Une référence se relit caractère par caractère quand
                // on la dicte au guichet.
                fontFeatures: const [FontFeature.tabularFigures()],
              ),
            ),
          ),
          if (onCopy != null)
            InkWell(
              onTap: onCopy,
              borderRadius: BorderRadius.circular(6),
              child: Padding(
                padding: const EdgeInsets.all(4),
                child: Icon(
                  Icons.copy_rounded,
                  size: 13,
                  color: koraColors.textMuted,
                ),
              ),
            ),
        ],
      ),
    );
  }
}

/// La frise en trois temps : déposé au hub, en route, arrivé.
///
/// Les pastilles disent l'étape franchie, le trait ce qui est derrière.
/// La maquette fait battre la pastille en cours ; ici elle est fixe —
/// une animation par carte dans une liste coûte un `Ticker` chacune,
/// pour un clignotement que personne ne regarde deux fois.
class _Progress extends StatelessWidget {
  const _Progress({
    required this.parcel,
    required this.reached,
    required this.locale,
    this.droppedAt,
    this.departedAt,
    this.arrivedAt,
  });

  final ColisParcel parcel;
  final int reached;
  final String locale;

  /// Quand chaque étape a été franchie, si le dossier le dit.
  final DateTime? droppedAt;
  final DateTime? departedAt;
  final DateTime? arrivedAt;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;
    final eta = parcel.eta;
    final arrival = parcel.destinationHubCity ?? parcel.destination;

    return Container(
      padding: const EdgeInsets.fromLTRB(12, 12, 12, 10),
      decoration: colisInsetDecoration(context),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          // Les pastilles se posent aux tiers de la largeur, centrées
          // sur les colonnes de libellés qui les suivent.
          SizedBox(
            height: 22,
            child: Stack(
              alignment: Alignment.center,
              children: [
                // Le rail complet, puis la part franchie par-dessus.
                Positioned.fill(
                  child: Padding(
                    padding: const EdgeInsets.symmetric(horizontal: 22),
                    child: Align(
                      alignment: Alignment.center,
                      child: Container(height: 2, color: koraColors.line),
                    ),
                  ),
                ),
                Positioned.fill(
                  child: Padding(
                    padding: const EdgeInsets.symmetric(horizontal: 22),
                    child: Align(
                      alignment: Alignment.center,
                      child: FractionallySizedBox(
                        widthFactor: ((reached - 1) / 2).clamp(0.0, 1.0),
                        alignment: Alignment.centerLeft,
                        child: Container(height: 2, color: AppColors.gold),
                      ),
                    ),
                  ),
                ),
                Row(
                  children: [
                    for (var step = 1; step <= 3; step++)
                      Expanded(
                        child: Align(
                          alignment: switch (step) {
                            1 => Alignment.centerLeft,
                            3 => Alignment.centerRight,
                            _ => Alignment.center,
                          },
                          child: _Dot(
                            done: reached > step,
                            active: reached == step,
                          ),
                        ),
                      ),
                  ],
                ),
              ],
            ),
          ),
          const SizedBox(height: 7),
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              _StepLabel(
                title: l10n.parcelsStepDropped,
                // L'heure du dépôt quand le jalon est là ; la ville du
                // guichet sinon, qui ne manque jamais.
                detail: droppedAt == null
                    ? parcel.depositHubCity ?? parcel.origin
                    : KoraDateFormats.timeIn(droppedAt!, locale),
                reached: reached >= 1,
                active: reached == 1,
                alignment: CrossAxisAlignment.start,
              ),
              _StepLabel(
                title: l10n.parcelsStepTransit,
                detail: departedAt == null
                    ? parcel.lineName
                    : l10n.parcelsStepDeparted(
                        KoraDateFormats.timeIn(departedAt!, locale),
                      ),
                reached: reached >= 2,
                active: reached == 2,
                alignment: CrossAxisAlignment.center,
              ),
              _StepLabel(
                title: arrival == null
                    ? l10n.colisArrival
                    : l10n.parcelsStepHub(arrival),
                // L'heure réelle de l'arrivée l'emporte sur l'estimation.
                detail: switch ((arrivedAt, eta)) {
                  (final DateTime at, _) => KoraDateFormats.timeIn(at, locale),
                  (_, final DateTime eta) => l10n.parcelsStepPlanned(
                    KoraDateFormats.timeIn(eta, locale),
                  ),
                  _ => null,
                },
                reached: reached >= 3,
                active: reached == 3,
                alignment: CrossAxisAlignment.end,
              ),
            ],
          ),
        ],
      ),
    );
  }
}

class _Dot extends StatelessWidget {
  const _Dot({required this.done, required this.active});

  final bool done;
  final bool active;

  @override
  Widget build(BuildContext context) {
    final koraColors = context.koraColors;

    if (done) {
      return Container(
        width: 22,
        height: 22,
        alignment: Alignment.center,
        // Doré plein, coche marine : l'étape franchie se voit d'un
        // coup d'œil, et le marine reste pour celle qui court.
        decoration: const BoxDecoration(
          color: AppColors.gold,
          shape: BoxShape.circle,
        ),
        child: const Icon(Icons.check_rounded, size: 13, color: AppColors.kora),
      );
    }

    if (active) {
      return Container(
        width: 22,
        height: 22,
        alignment: Alignment.center,
        decoration: BoxDecoration(
          color: context.koraTitleColor,
          shape: BoxShape.circle,
          border: Border.all(
            color: context.koraTitleColor.withValues(alpha: 0.2),
            width: 3,
          ),
        ),
        // Le creux prend la couleur de la carte : blanc sur le marine
        // du thème clair, marine sur le blanc du thème sombre.
        child: Container(
          width: 6,
          height: 6,
          decoration: BoxDecoration(
            color: koraColors.surface,
            shape: BoxShape.circle,
          ),
        ),
      );
    }

    return Container(
      width: 22,
      height: 22,
      alignment: Alignment.center,
      decoration: BoxDecoration(
        color: koraColors.surface,
        shape: BoxShape.circle,
        border: Border.all(color: koraColors.line, width: 2),
      ),
      child: Container(
        width: 5,
        height: 5,
        decoration: BoxDecoration(
          color: koraColors.textMuted.withValues(alpha: 0.6),
          shape: BoxShape.circle,
        ),
      ),
    );
  }
}

class _StepLabel extends StatelessWidget {
  const _StepLabel({
    required this.title,
    required this.detail,
    required this.reached,
    required this.active,
    required this.alignment,
  });

  final String title;

  /// La ville, la ligne ou l'heure prévue — selon ce que le dossier
  /// publie. `null` quand rien ne la renseigne.
  final String? detail;

  final bool reached;
  final bool active;
  final CrossAxisAlignment alignment;

  @override
  Widget build(BuildContext context) {
    final koraColors = context.koraColors;
    // Le marine pour l'étape en cours, le titre pour celles qui sont
    // derrière, l'atténué pour ce qui reste à venir. Le doré dit déjà
    // l'étape franchie sur la pastille : l'écrire aussi en doré, sur
    // blanc, ne se lirait plus.
    final tint = active
        ? context.koraTitleColor
        : reached
        ? context.koraTitleColor
        : koraColors.textMuted;

    return Expanded(
      child: Column(
        crossAxisAlignment: alignment,
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(
            title,
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            textAlign: switch (alignment) {
              CrossAxisAlignment.end => TextAlign.end,
              CrossAxisAlignment.center => TextAlign.center,
              _ => TextAlign.start,
            },
            style: TextStyle(
              color: tint,
              fontSize: 11,
              height: 1.1,
              fontWeight: reached ? FontWeight.w800 : FontWeight.w600,
            ),
          ),
          if (detail case final detail?) ...[
            const SizedBox(height: 3),
            Text(
              detail,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              textAlign: switch (alignment) {
                CrossAxisAlignment.end => TextAlign.end,
                CrossAxisAlignment.center => TextAlign.center,
                _ => TextAlign.start,
              },
              style: TextStyle(
                color: koraColors.textMuted,
                fontSize: 10.5,
                height: 1.1,
              ),
            ),
          ],
        ],
      ),
    );
  }
}

/// Les deux cases d'acheminement : dernier pointage et arrivée estimée.
///
/// Toutes deux présentes, même sans valeur : le serveur ne calcule
/// l'arrivée qu'une fois le départ affecté, et faire disparaître la
/// case ce jour-là donnait une carte différente d'un colis à l'autre,
/// sans qu'on sache laquelle manquait. Un tiret dit qu'il n'y a rien
/// encore ; l'absence ne disait rien du tout.
class _Moments extends StatelessWidget {
  const _Moments({
    required this.parcel,
    required this.locale,
    required this.lastUpdate,
  });

  final ColisParcel parcel;
  final String locale;

  /// Le relevé de position du car, ou à défaut le dernier jalon.
  final DateTime? lastUpdate;

  String _moment(BuildContext context, DateTime date) {
    final now = DateTime.now();
    final time = KoraDateFormats.timeIn(date, locale);
    final sameDay =
        date.year == now.year && date.month == now.month && date.day == now.day;

    return sameDay
        ? context.l10n.colisTodayAt(time)
        : '${KoraDateFormats.dayMonthIn(date, locale)} · $time';
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final eta = parcel.eta;

    return Padding(
      padding: const EdgeInsets.only(top: 10),
      // Les deux cases gardent la même hauteur : « Arrivée estimée
      // (ETA) » tient sur deux lignes là où « Dernière mise à jour »
      // n'en prend qu'une, et sans cela l'une flottait au-dessus de
      // l'autre.
      child: IntrinsicHeight(
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Expanded(
              child: _Moment(
                label: l10n.parcelsLastUpdate,
                value: lastUpdate == null
                    ? _empty
                    : _moment(context, lastUpdate!),
              ),
            ),
            const SizedBox(width: 8),
            Expanded(
              child: _Moment(
                label: l10n.parcelsEta,
                value: eta == null ? _empty : _moment(context, eta),
                strong: eta != null,
              ),
            ),
          ],
        ),
      ),
    );
  }

  /// Le cadratin : plus large qu'un trait d'union, et c'est le signe
  /// typographique d'une valeur absente.
  static const String _empty = '—';
}

class _Moment extends StatelessWidget {
  const _Moment({
    required this.label,
    required this.value,
    this.strong = false,
  });

  final String label;
  final String value;

  /// L'arrivée estimée se lit en marine : c'est elle qu'on cherche.
  final bool strong;

  @override
  Widget build(BuildContext context) {
    final koraColors = context.koraColors;

    return Container(
      padding: const EdgeInsets.all(10),
      decoration: colisInsetDecoration(context),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(
            label,
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: TextStyle(
              color: koraColors.textMuted,
              fontSize: 11,
              fontWeight: FontWeight.w600,
            ),
          ),
          const SizedBox(height: 2),
          Text(
            value,
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: TextStyle(
              color: strong ? context.koraTitleColor : koraColors.textPrimary,
              fontSize: 12.5,
              fontWeight: FontWeight.w800,
            ),
          ),
        ],
      ),
    );
  }
}

/// Le point qui bat devant l'état en cours.
///
/// La maquette le fait pulser pour dire que l'étape court toujours.
/// Il ne s'allume que sur un dossier qui avance : un seul `Ticker` par
/// carte, et aucune sur les trois ou quatre cartes closes d'une liste.
class _Pulse extends StatefulWidget {
  const _Pulse({required this.color});

  final Color color;

  @override
  State<_Pulse> createState() => _PulseState();
}

class _PulseState extends State<_Pulse> with SingleTickerProviderStateMixin {
  late final AnimationController _controller = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 1100),
  );

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    // Le système peut demander moins d'animation — vestibulaire, ou
    // simple économie de batterie. On le respecte : le point reste
    // alors allumé, et dit la même chose sans bouger.
    //
    // C'est ici et non dans `build` : lancer un ticker en construisant
    // l'arbre est un effet de bord, et `didChangeDependencies` est le
    // seul endroit qui voie le `MediaQuery` avant le premier rendu.
    if (MediaQuery.disableAnimationsOf(context)) {
      _controller.stop();
    } else if (!_controller.isAnimating) {
      _controller.repeat(reverse: true);
    }
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return FadeTransition(
      // Jamais tout à fait éteint : un point qui disparaît fait croire
      // à un défaut d'affichage.
      opacity: Tween<double>(
        begin: 1,
        end: 0.25,
      ).animate(CurvedAnimation(parent: _controller, curve: Curves.easeInOut)),
      child: Container(
        width: 7,
        height: 7,
        decoration: BoxDecoration(color: widget.color, shape: BoxShape.circle),
      ),
    );
  }
}
