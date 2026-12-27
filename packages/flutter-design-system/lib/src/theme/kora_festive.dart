import 'dart:math' as math;

import 'package:flutter/material.dart';
import 'package:flutter_svg/flutter_svg.dart';

import '../colors/app_colors.dart';

/// Habillage saisonnier « Fêtes de fin d'année » — concept
/// **« En route vers 2027 »** (ticket MEZ-236, maquette validée).
///
/// Ce module ne porte que le **visuel** partagé (dégradé, couleurs
/// d'accent, art vectoriel). L'**activation** (drapeau de build aujourd'hui,
/// réglage admin plus tard) est décidée côté app, qui passe le résultat aux
/// widgets : le design system ne lit aucun environnement lui-même, pour
/// rester réutilisable et testable.
///
/// Les couleurs d'accent complètent la marque (navy + or) sans la remplacer :
/// vert sapin, rouge « baie », blanc neige — repris tels quels de la
/// maquette « En route vers 2027 ».
class KoraFestive {
  const KoraFestive._();

  /// Drapeau d'activation du festif pour les composants qui ne reçoivent pas
  /// de paramètre dédié — notamment [KoraButton], décoré sur toute l'app
  /// (concept « Cadeaux et feux »).
  ///
  /// Le design system ne lit aucun environnement : **l'app le règle au
  /// démarrage** (`KoraFestive.enabled = FestiveTheme.isActive;`). Par défaut
  /// `false` → composants strictement standards, et désactivation triviale
  /// l'année prochaine (un seul point à basculer).
  static bool enabled = false;

  /// Vert sapin des décors de Noël. CSS maquette : `#2FA56F`.
  static const Color sapin = Color(0xFF2FA56F);

  /// Rouge « baie » festif, distinct du rouge sémantique [AppColors.danger].
  /// CSS maquette : `#D8483F` (étincelles) / `#B8352E` (cadeaux).
  static const Color berry = Color(0xFFD8483F);

  /// Dégradé vertical de l'en-tête festif (remplace le dégradé navy
  /// diagonal du hero standard). CSS : `linear-gradient(180deg, #001741 0,
  /// #002a63 60%, #0a468f 84%)`.
  static const LinearGradient heroGradient = LinearGradient(
    begin: Alignment.topCenter,
    end: Alignment.bottomCenter,
    colors: [Color(0xFF001741), Color(0xFF002A63), Color(0xFF0A468F)],
    stops: [0, 0.6, 0.84],
  );

  /// Hauteur de référence de l'art du hero (viewBox 360×315 de la maquette).
  static const double heroArtHeight = 315;

  /// Chemin de l'art vectoriel du hero festif (ciel étoilé, étincelles,
  /// village enneigé, sapins et petit train « 2027 »).
  static const String heroArtAsset = 'assets/festive/home_hero_2027.svg';

  /// Guirlande lumineuse horizontale (concept « Guirlande ») : fil vert +
  /// ampoules dorées/rouges/bleues/vertes. Motif festif des onglets
  /// Voyages, Wallet et Profil.
  static const String garlandAsset = 'assets/festive/garland_top.svg';

  /// Calque festif de l'en-tête navy du Profil (concept « Guirlande ») :
  /// guirlande teintée pour le navy, trois boules suspendues (rouge, boule
  /// dorée « 2027 », bleue) et un petit sapin d'angle. Transparent, à
  /// superposer sur l'en-tête existant (360×251).
  static const String profilHeaderAsset =
      'assets/festive/profil_header_2027.svg';

  /// Bande festive de l'onglet Colis (concept « Cadeaux et feux ») :
  /// confettis/pétards multicolores et étincelles de feux d'artifice.
  static const String colisHeaderAsset = 'assets/festive/colis_header_2027.svg';
}

/// Art vectoriel décoratif du hero festif « En route vers 2027 », posé
/// par-dessus le dégradé [KoraFestive.heroGradient].
///
/// Purement décoratif (`aria-hidden` d'origine) : exclu de la sémantique.
/// Le SVG a un viewBox 360×315 ; il est étiré sur toute la largeur de
/// l'en-tête, aligné en bas pour que le village et les sapins reposent sur
/// la bande de neige, quelle que soit la largeur de l'écran.
class KoraFestiveHeroArt extends StatelessWidget {
  const KoraFestiveHeroArt({super.key});

  @override
  Widget build(BuildContext context) {
    return ExcludeSemantics(
      child: SvgPicture.asset(
        KoraFestive.heroArtAsset,
        package: 'flutter_design_system',
        fit: BoxFit.fitWidth,
        alignment: Alignment.bottomCenter,
      ),
    );
  }
}

/// Guirlande lumineuse horizontale **animée** (concept « Guirlande ») à poser
/// en haut d'un écran — onglets Voyages et Wallet en thème festif.
///
/// Les ampoules « défilent » : une onde de lumière parcourt le fil en boucle
/// (effet chenillard), chaque ampoule s'allumant à son tour. Purement
/// décoratif → exclu de la sémantique ; étirée sur toute la largeur, ratio
/// 360:60 de la maquette, repeinte dans un [RepaintBoundary].
class KoraFestiveGarland extends StatefulWidget {
  const KoraFestiveGarland({super.key});

  @override
  State<KoraFestiveGarland> createState() => _KoraFestiveGarlandState();
}

class _KoraFestiveGarlandState extends State<KoraFestiveGarland>
    with SingleTickerProviderStateMixin {
  late final AnimationController _controller;

  @override
  void initState() {
    super.initState();
    _controller = AnimationController(
      vsync: this,
      duration: const Duration(milliseconds: 3200),
    )..repeat();
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return ExcludeSemantics(
      child: RepaintBoundary(
        child: AspectRatio(
          aspectRatio: 360 / 60,
          child: CustomPaint(
            painter: _GarlandPainter(progress: _controller),
            size: Size.infinite,
          ),
        ),
      ),
    );
  }
}

/// Calque festif de l'en-tête navy du Profil (concept « Guirlande ») :
/// guirlande, boules suspendues « 2027 » et sapin d'angle, à superposer en
/// `Positioned.fill` sur l'en-tête existant (il garde son dégradé, son
/// cercle filaire et son biseau doré).
class KoraFestiveProfilHeaderArt extends StatelessWidget {
  const KoraFestiveProfilHeaderArt({super.key});

  @override
  Widget build(BuildContext context) {
    return ExcludeSemantics(
      child: SvgPicture.asset(
        KoraFestive.profilHeaderAsset,
        package: 'flutter_design_system',
        fit: BoxFit.fitWidth,
        alignment: Alignment.topCenter,
      ),
    );
  }
}

/// Bande festive **animée** de l'onglet Colis (concept « Cadeaux et feux ») :
/// confettis multicolores qui tournoient et dérivent doucement, et étincelles
/// de feux d'artifice qui scintillent. À poser en haut de l'écran via le slot
/// de `ScreenHeader`.
///
/// Purement décoratif → exclu de la sémantique ; ratio 360:56, repeint dans un
/// [RepaintBoundary]. Boucle sans saut (cycles entiers).
class KoraFestiveColisHeaderArt extends StatefulWidget {
  const KoraFestiveColisHeaderArt({super.key});

  @override
  State<KoraFestiveColisHeaderArt> createState() =>
      _KoraFestiveColisHeaderArtState();
}

class _KoraFestiveColisHeaderArtState extends State<KoraFestiveColisHeaderArt>
    with SingleTickerProviderStateMixin {
  late final AnimationController _controller;
  late final List<_Confetto> _confetti;
  late final List<_Sparkle> _sparkles;

  @override
  void initState() {
    super.initState();
    final random = math.Random(236);
    _confetti = List<_Confetto>.generate(18, (_) => _Confetto.random(random));
    _sparkles = <_Sparkle>[
      _Sparkle(x: 0.12, y: 0.42, color: KoraFestive.sapin, cycles: 2, phase: 0),
      _Sparkle(x: 0.5, y: 0.3, color: AppColors.gold, cycles: 3, phase: 0.33),
      _Sparkle(
        x: 0.86,
        y: 0.46,
        color: KoraFestive.berry,
        cycles: 2,
        phase: 0.66,
      ),
    ];
    _controller = AnimationController(
      vsync: this,
      duration: const Duration(milliseconds: 4200),
    )..repeat();
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return ExcludeSemantics(
      child: RepaintBoundary(
        child: AspectRatio(
          aspectRatio: 360 / 56,
          child: CustomPaint(
            painter: _ColisBandPainter(
              progress: _controller,
              confetti: _confetti,
              sparkles: _sparkles,
            ),
            size: Size.infinite,
          ),
        ),
      ),
    );
  }
}

/// Bloc « Joyeuses fêtes » de bas de page (onglets Voyages et Colis) :
/// une guirlande lumineuse animée encadrée de deux sapins, puis un vœu
/// et une signature. Les textes viennent de l'app (l10n) ; le design system
/// ne porte que le décor.
class KoraFestiveGreeting extends StatelessWidget {
  const KoraFestiveGreeting({
    super.key,
    required this.title,
    required this.subtitle,
  });

  /// Ex. « Joyeuses fêtes ».
  final String title;

  /// Ex. « Toute l'équipe KORA\nvous accompagne. ».
  final String subtitle;

  @override
  Widget build(BuildContext context) {
    return Column(
      mainAxisSize: MainAxisSize.min,
      children: [
        const ExcludeSemantics(
          child: RepaintBoundary(
            child: SizedBox(
              height: 70,
              width: double.infinity,
              child: _GreetingGarland(),
            ),
          ),
        ),
        const SizedBox(height: 6),
        // Les deux bouquets de houx flanquent le titre (et non la guirlande,
        // où ils se perdaient dans les ampoules).
        Row(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            const _SprigMark(),
            const SizedBox(width: 10),
            Flexible(
              child: Text(
                title,
                textAlign: TextAlign.center,
                style: const TextStyle(
                  color: AppColors.kora,
                  fontSize: 19,
                  height: 1.35,
                  fontWeight: FontWeight.w800,
                  letterSpacing: -0.3,
                ),
              ),
            ),
            const SizedBox(width: 10),
            const _SprigMark(),
          ],
        ),
        const SizedBox(height: 6),
        Text(
          subtitle,
          textAlign: TextAlign.center,
          style: const TextStyle(
            color: Color(0xFF5F6675),
            fontSize: 12,
            height: 1.35,
            fontWeight: FontWeight.w400,
          ),
        ),
      ],
    );
  }
}

/// Un petit bouquet de houx (aiguilles vertes + trois baies), posé de part et
/// d'autre du titre du bloc [KoraFestiveGreeting].
class _SprigMark extends StatelessWidget {
  const _SprigMark();

  @override
  Widget build(BuildContext context) {
    return const IgnorePointer(
      child: SizedBox(
        width: 30,
        height: 26,
        child: CustomPaint(painter: _SprigMarkPainter()),
      ),
    );
  }
}

class _SprigMarkPainter extends CustomPainter {
  const _SprigMarkPainter();

  @override
  void paint(Canvas canvas, Size size) {
    final cx = size.width / 2;
    final cy = size.height - 3;
    final needle = Paint()
      ..style = PaintingStyle.stroke
      ..strokeWidth = 1.8
      ..strokeCap = StrokeCap.round;
    for (final a in const [-1.1, -0.75, -0.4, 0.0, 0.4, 0.75, 1.1]) {
      const len = 13.0;
      needle.color = a.abs() < 0.5 ? KoraFestive.sapin : _wireColor;
      canvas.drawLine(
        Offset(cx, cy),
        Offset(cx + math.sin(a) * len, cy - math.cos(a) * len),
        needle,
      );
    }
    canvas.drawCircle(
      Offset(cx - 5, cy - 3),
      2.4,
      Paint()..color = KoraFestive.berry,
    );
    canvas.drawCircle(
      Offset(cx + 5, cy - 2),
      2.6,
      Paint()..color = AppColors.gold,
    );
    canvas.drawCircle(Offset(cx, cy - 8), 2.2, Paint()..color = _bulbBlue);
  }

  @override
  bool shouldRepaint(_SprigMarkPainter oldDelegate) => false;
}

/// Guirlande animée du bloc [KoraFestiveGreeting] : les lumières plus deux
/// petits sapins d'extrémité.
class _GreetingGarland extends StatefulWidget {
  const _GreetingGarland();

  @override
  State<_GreetingGarland> createState() => _GreetingGarlandState();
}

class _GreetingGarlandState extends State<_GreetingGarland>
    with SingleTickerProviderStateMixin {
  late final AnimationController _controller;

  @override
  void initState() {
    super.initState();
    _controller = AnimationController(
      vsync: this,
      duration: const Duration(milliseconds: 3200),
    )..repeat();
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return CustomPaint(
      painter: _GarlandPainter(progress: _controller, sprigs: false),
      size: Size.infinite,
    );
  }
}

/// Décor festif de la carte « Votre colis, toujours à portée » (concept
/// « Cadeaux et feux ») : un ruban rouge drapé sur le haut de la carte et un
/// nœud doré centré posé dessus. À poser sur le bord supérieur de la carte
/// (p. ex. `Positioned(top: 0)` dans sa `Stack`) ; tout le décor tient dans
/// sa boîte, sans débord, pour survivre au rognage d'une `ListView`.
class KoraFestiveColisCardDecor extends StatelessWidget {
  const KoraFestiveColisCardDecor({super.key, this.cornerRadius = 25});

  /// Rayon des coins hauts de la carte, pour y épouser le ruban.
  final double cornerRadius;

  @override
  Widget build(BuildContext context) {
    return ExcludeSemantics(
      child: RepaintBoundary(
        child: CustomPaint(
          painter: _ColisCardDecorPainter(cornerRadius: cornerRadius),
          size: Size.infinite,
        ),
      ),
    );
  }
}

/// Couche animée de fond du hero festif « En route vers 2027 » : neige qui
/// tombe et étoiles qui scintillent, **derrière** l'art vectoriel (bus,
/// village, sapins) et par-dessus le dégradé « ciel de nuit ».
///
/// À poser en `Positioned.fill` juste avant [KoraFestiveHeroArt] dans la pile
/// du hero. Purement décoratif → exclu de la sémantique, et [IgnorePointer]
/// pour laisser passer le toucher vers la cloche de notifications au-dessus.
///
/// L'animation boucle de façon **parfaitement cyclique** : chaque élément
/// parcourt un nombre entier de cycles sur la période, donc aucune
/// discontinuité (« saut ») au rebouclage. Un seul [AnimationController]
/// pilote tout le calque, redessiné dans un [RepaintBoundary] pour ne pas
/// repeindre le reste de l'en-tête.
class KoraFestiveHeroBackdrop extends StatefulWidget {
  const KoraFestiveHeroBackdrop({super.key});

  @override
  State<KoraFestiveHeroBackdrop> createState() =>
      _KoraFestiveHeroBackdropState();
}

class _KoraFestiveHeroBackdropState extends State<KoraFestiveHeroBackdrop>
    with SingleTickerProviderStateMixin {
  late final AnimationController _controller;
  late final List<_Snowflake> _flakes;
  late final List<_TwinkleStar> _stars;

  @override
  void initState() {
    super.initState();
    // Disposition déterministe (graine fixe) : le décor reste identique d'un
    // lancement à l'autre, et les tests de rendu sont reproductibles.
    final random = math.Random(2027);
    _flakes = List<_Snowflake>.generate(26, (_) => _Snowflake.random(random));
    _stars = List<_TwinkleStar>.generate(
      16,
      (_) => _TwinkleStar.random(random),
    );
    _controller = AnimationController(
      vsync: this,
      // Période longue : neige lente et scintillement doux.
      duration: const Duration(seconds: 12),
    )..repeat();
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return ExcludeSemantics(
      child: IgnorePointer(
        child: RepaintBoundary(
          child: CustomPaint(
            painter: _FestiveSkyPainter(
              progress: _controller,
              flakes: _flakes,
              stars: _stars,
            ),
            size: Size.infinite,
          ),
        ),
      ),
    );
  }
}

/// Un flocon : position horizontale, rayon, et nombres **entiers** de cycles
/// de chute et d'oscillation sur la période (pour une boucle sans saut).
class _Snowflake {
  const _Snowflake({
    required this.x,
    required this.radius,
    required this.opacity,
    required this.fallCycles,
    required this.swayCycles,
    required this.swayAmplitude,
    required this.phase,
  });

  factory _Snowflake.random(math.Random random) {
    return _Snowflake(
      x: random.nextDouble(),
      radius: 1.2 + random.nextDouble() * 1.8,
      opacity: 0.45 + random.nextDouble() * 0.45,
      // 1 ou 2 chutes complètes sur la période : lent.
      fallCycles: 1 + random.nextInt(2),
      swayCycles: 1 + random.nextInt(2),
      swayAmplitude: 6 + random.nextDouble() * 12,
      phase: random.nextDouble(),
    );
  }

  final double x;
  final double radius;
  final double opacity;
  final int fallCycles;
  final int swayCycles;
  final double swayAmplitude;
  final double phase;
}

/// Une étoile scintillante : position fixe (haut du ciel) et pulsation
/// d'opacité sur un nombre entier de cycles.
class _TwinkleStar {
  const _TwinkleStar({
    required this.x,
    required this.y,
    required this.radius,
    required this.twinkleCycles,
    required this.phase,
    required this.gold,
  });

  factory _TwinkleStar.random(math.Random random) {
    return _TwinkleStar(
      x: random.nextDouble(),
      // Confinées au tiers supérieur : le ciel, pas le village.
      y: 0.03 + random.nextDouble() * 0.4,
      radius: 0.8 + random.nextDouble() * 1.4,
      twinkleCycles: 2 + random.nextInt(3),
      phase: random.nextDouble(),
      // Quelques étoiles dorées parmi les blanches, en rappel de la marque.
      gold: random.nextDouble() < 0.3,
    );
  }

  /// Variante pour le calque de scintillement posé AU-DESSUS d'un décor : la
  /// bande verticale du ciel est réglable et les étoiles sont un peu plus
  /// grosses pour rester lisibles par-dessus un SVG.
  factory _TwinkleStar.randomIn(math.Random random, double topFraction) {
    return _TwinkleStar(
      x: random.nextDouble(),
      y: 0.03 + random.nextDouble() * topFraction,
      radius: 1.0 + random.nextDouble() * 1.6,
      twinkleCycles: 2 + random.nextInt(3),
      phase: random.nextDouble(),
      gold: random.nextDouble() < 0.33,
    );
  }

  final double x;
  final double y;
  final double radius;
  final int twinkleCycles;
  final double phase;
  final bool gold;
}

class _FestiveSkyPainter extends CustomPainter {
  _FestiveSkyPainter({
    required this.progress,
    required this.flakes,
    required this.stars,
  }) : super(repaint: progress);

  final Animation<double> progress;
  final List<_Snowflake> flakes;
  final List<_TwinkleStar> stars;

  static const double _twoPi = math.pi * 2;

  @override
  void paint(Canvas canvas, Size size) {
    final t = progress.value; // 0 → 1, rebouclé
    final starPaint = Paint();

    // Étoiles scintillantes (dessinées en premier : les flocons passent
    // devant).
    for (final star in stars) {
      final pulse =
          0.5 + 0.5 * math.sin(_twoPi * (t * star.twinkleCycles + star.phase));
      final opacity = 0.25 + pulse * 0.6;
      starPaint.color = (star.gold ? AppColors.gold : AppColors.white)
          .withValues(alpha: opacity);
      canvas.drawCircle(
        Offset(star.x * size.width, star.y * size.height),
        star.radius,
        starPaint,
      );
    }

    // Flocons qui tombent, avec une légère oscillation latérale.
    final flakePaint = Paint()..color = AppColors.white;
    for (final flake in flakes) {
      final fall = (flake.phase + t * flake.fallCycles) % 1.0;
      final sway =
          math.sin(_twoPi * (t * flake.swayCycles + flake.phase)) *
          flake.swayAmplitude;
      final dx = flake.x * size.width + sway;
      final dy = fall * size.height;
      flakePaint.color = AppColors.white.withValues(alpha: flake.opacity);
      canvas.drawCircle(Offset(dx, dy), flake.radius, flakePaint);
    }
  }

  @override
  bool shouldRepaint(_FestiveSkyPainter oldDelegate) => false;
}

/// Calque d'**étoiles scintillantes** (sans neige) à superposer AU-DESSUS d'un
/// décor festif existant : les étoiles fixes d'un SVG (hero de l'accueil,
/// en-tête du profil) ne scintillent pas, celui-ci ajoute le scintillement
/// par-dessus — chaque étoile pulse avec un léger halo. Purement décoratif →
/// exclu de la sémantique, `IgnorePointer` pour laisser passer le toucher, et
/// repeint dans un [RepaintBoundary].
class KoraFestiveTwinkleStars extends StatefulWidget {
  const KoraFestiveTwinkleStars({
    super.key,
    this.starCount = 18,
    this.topFraction = 0.46,
    this.seed = 2027,
  });

  /// Nombre d'étoiles.
  final int starCount;

  /// Hauteur (fraction) de la bande de ciel où les étoiles apparaissent,
  /// depuis le haut.
  final double topFraction;

  /// Graine du tirage : disposition déterministe et tests reproductibles.
  final int seed;

  @override
  State<KoraFestiveTwinkleStars> createState() =>
      _KoraFestiveTwinkleStarsState();
}

class _KoraFestiveTwinkleStarsState extends State<KoraFestiveTwinkleStars>
    with SingleTickerProviderStateMixin {
  late final AnimationController _controller;
  late final List<_TwinkleStar> _stars;

  @override
  void initState() {
    super.initState();
    final random = math.Random(widget.seed);
    _stars = List<_TwinkleStar>.generate(
      widget.starCount,
      (_) => _TwinkleStar.randomIn(random, widget.topFraction),
    );
    _controller = AnimationController(
      vsync: this,
      duration: const Duration(seconds: 6),
    )..repeat();
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return ExcludeSemantics(
      child: IgnorePointer(
        child: RepaintBoundary(
          child: CustomPaint(
            painter: _TwinkleStarsPainter(progress: _controller, stars: _stars),
            size: Size.infinite,
          ),
        ),
      ),
    );
  }
}

class _TwinkleStarsPainter extends CustomPainter {
  _TwinkleStarsPainter({required this.progress, required this.stars})
    : super(repaint: progress);

  final Animation<double> progress;
  final List<_TwinkleStar> stars;

  static const double _twoPi = math.pi * 2;

  @override
  void paint(Canvas canvas, Size size) {
    final t = progress.value;
    final core = Paint();
    final glow = Paint()
      ..maskFilter = const MaskFilter.blur(BlurStyle.normal, 2.2);
    for (final star in stars) {
      final pulse =
          0.5 + 0.5 * math.sin(_twoPi * (t * star.twinkleCycles + star.phase));
      final color = star.gold ? AppColors.gold : AppColors.white;
      final center = Offset(star.x * size.width, star.y * size.height);
      final r = star.radius * (0.7 + 0.6 * pulse);
      // Halo doux qui respire, puis le cœur de l'étoile.
      glow.color = color.withValues(alpha: 0.08 + 0.22 * pulse);
      canvas.drawCircle(center, r * 2.4, glow);
      core.color = color.withValues(alpha: 0.45 + 0.55 * pulse);
      canvas.drawCircle(center, r, core);
    }
  }

  @override
  bool shouldRepaint(_TwinkleStarsPainter oldDelegate) => false;
}

/// Calque de **feux d'artifice animés** à superposer sur un décor festif (le
/// ciel du hero de l'accueil a des feux figés dans son SVG : ce calque ajoute
/// des éclats qui gonflent puis s'estompent, posés aux mêmes endroits pour que
/// les feux « repartent » en boucle). Purement décoratif → exclu de la
/// sémantique, `IgnorePointer`, repeint dans un [RepaintBoundary].
class KoraFestiveFireworks extends StatefulWidget {
  const KoraFestiveFireworks({super.key});

  @override
  State<KoraFestiveFireworks> createState() => _KoraFestiveFireworksState();
}

class _KoraFestiveFireworksState extends State<KoraFestiveFireworks>
    with SingleTickerProviderStateMixin {
  late final AnimationController _controller;

  @override
  void initState() {
    super.initState();
    _controller = AnimationController(
      vsync: this,
      duration: const Duration(milliseconds: 4500),
    )..repeat();
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return ExcludeSemantics(
      child: IgnorePointer(
        child: RepaintBoundary(
          child: CustomPaint(
            painter: _FireworksPainter(_controller),
            size: Size.infinite,
          ),
        ),
      ),
    );
  }
}

class _FireworksPainter extends CustomPainter {
  _FireworksPainter(this.progress) : super(repaint: progress);

  final Animation<double> progress;

  /// (x, y, rayon en fraction de largeur, couleur, déphasage) de chaque éclat,
  /// calés sur les feux figés du SVG de l'accueil (haut-droite du ciel).
  static const List<(double, double, double, Color, double)> _bursts = [
    (0.57, 0.28, 0.052, AppColors.gold, 0.0),
    (0.77, 0.22, 0.044, KoraFestive.sapin, 0.34),
    (0.69, 0.41, 0.040, KoraFestive.berry, 0.67),
  ];

  @override
  void paint(Canvas canvas, Size size) {
    final t = progress.value;
    final w = size.width;
    final h = size.height;
    for (final (x, y, rf, color, phase) in _bursts) {
      _firework(canvas, Offset(x * w, y * h), rf * w, color, (t + phase) % 1.0);
    }
  }

  /// Un feu d'artifice à l'instant [localT] (0→1) : la gerbe grandit (easeOut)
  /// pendant que l'ensemble s'estompe, puis se rallume.
  void _firework(
    Canvas canvas,
    Offset c,
    double r,
    Color color,
    double localT,
  ) {
    final grow = 0.3 + 0.7 * Curves.easeOut.transform(localT);
    final alpha = (localT < 0.12 ? localT / 0.12 : 1.0 - (localT - 0.12) / 0.88)
        .clamp(0.0, 1.0);
    final rr = r * grow;
    final line = Paint()
      ..color = color.withValues(alpha: 0.9 * alpha)
      ..strokeWidth = 1.2
      ..strokeCap = StrokeCap.round;
    final tip = Paint()..color = color.withValues(alpha: alpha);
    for (var i = 0; i < 12; i++) {
      final a = i * math.pi / 6;
      final inner = Offset(
        c.dx + math.cos(a) * rr * 0.45,
        c.dy + math.sin(a) * rr * 0.45,
      );
      final outer = Offset(c.dx + math.cos(a) * rr, c.dy + math.sin(a) * rr);
      canvas.drawLine(inner, outer, line);
      canvas.drawCircle(outer, 1.2 * alpha, tip);
    }
  }

  @override
  bool shouldRepaint(_FireworksPainter oldDelegate) =>
      oldDelegate.progress != progress;
}

// Couleurs des décors vectoriels festifs (reprises de la maquette).
const Color _wireColor = Color(0xFF1C7A52);
const Color _socketColor = Color(0xFF0E5C3B);
const Color _bulbBlue = Color(0xFF0057B8);
const Color _ribbonRed = Color(0xFFB8352E);
const Color _ribbonRedDark = Color(0xFF8F2620);
const Color _bowGoldDark = Color(0xFFC98A00);

/// Palette des ampoules, dans l'ordre de la maquette : or, rouge baie, bleu,
/// vert sapin.
const List<Color> _bulbPalette = [
  AppColors.gold,
  KoraFestive.berry,
  _bulbBlue,
  KoraFestive.sapin,
];

/// Peint la guirlande lumineuse : le fil vert, puis les ampoules, chacune
/// allumée à son tour pour donner l'effet « chenillard » (les lumières
/// défilent le long du fil). Optionnellement deux petits sapins d'extrémité
/// pour le bloc de vœux.
class _GarlandPainter extends CustomPainter {
  _GarlandPainter({required this.progress, this.sprigs = false})
    : super(repaint: progress);

  final Animation<double> progress;
  final bool sprigs;

  static const double _twoPi = math.pi * 2;

  /// (x, y, index de couleur) de chaque ampoule, viewBox 360×60.
  static const List<(double, double, int)> _bulbs = [
    (3.5, 38.0, 0),
    (34.5, 41.3, 1),
    (65.5, 38.0, 2),
    (100.5, 38.0, 3),
    (131.5, 41.3, 0),
    (162.5, 38.0, 1),
    (197.5, 38.0, 2),
    (228.5, 41.3, 3),
    (259.5, 38.0, 0),
    (294.5, 38.0, 1),
    (325.5, 41.3, 2),
    (356.5, 38.0, 3),
  ];

  @override
  void paint(Canvas canvas, Size size) {
    final s = size.width / 360;
    final t = progress.value;

    canvas.save();
    canvas.scale(s);

    // Le fil, suspendu en festons.
    final wire = Path()
      ..moveTo(-14, 27)
      ..quadraticBezierTo(34.5, 43, 83, 27)
      ..quadraticBezierTo(131.5, 43, 180, 27)
      ..quadraticBezierTo(228.5, 43, 277, 27)
      ..quadraticBezierTo(325.5, 43, 374, 27);
    canvas.drawPath(
      wire,
      Paint()
        ..style = PaintingStyle.stroke
        ..strokeWidth = 1.6
        ..color = _wireColor,
    );

    final glow = Paint();
    final socket = Paint()..color = _socketColor;
    final bulb = Paint();
    final highlight = Paint()..color = AppColors.white;

    for (var i = 0; i < _bulbs.length; i++) {
      final (x, y, c) = _bulbs[i];
      final color = _bulbPalette[c];
      // Onde de lumière qui parcourt le fil : décalage de phase par ampoule.
      final val = 0.5 + 0.5 * math.cos(_twoPi * (2 * t - i * 0.12));

      glow.color = color.withValues(alpha: 0.12 + 0.3 * val);
      canvas.drawCircle(Offset(x, y), 7.2, glow);

      canvas.drawRect(Rect.fromLTWH(x - 1.45, y - 6.5, 2.9, 3.1), socket);

      bulb.color = color.withValues(alpha: 0.5 + 0.5 * val);
      canvas.drawOval(
        Rect.fromCenter(center: Offset(x, y), width: 5.6, height: 8),
        bulb,
      );

      if (val > 0.6) {
        highlight.color = AppColors.white.withValues(alpha: (val - 0.6) * 2);
        canvas.drawCircle(Offset(x - 1.2, y - 1), 1.1, highlight);
      }
    }

    if (sprigs) {
      _drawSprig(canvas, 40, 54);
      _drawSprig(canvas, 320, 54);
    }

    canvas.restore();
  }

  void _drawSprig(Canvas canvas, double cx, double cy) {
    final needle = Paint()
      ..style = PaintingStyle.stroke
      ..strokeWidth = 1.8
      ..strokeCap = StrokeCap.round;
    for (final a in const [-1.1, -0.75, -0.4, 0.0, 0.4, 0.75, 1.1]) {
      const len = 13.0;
      needle.color = a.abs() < 0.5 ? KoraFestive.sapin : _wireColor;
      canvas.drawLine(
        Offset(cx, cy),
        Offset(cx + math.sin(a) * len, cy - math.cos(a) * len),
        needle,
      );
    }
    canvas.drawCircle(
      Offset(cx - 5, cy - 3),
      2.4,
      Paint()..color = KoraFestive.berry,
    );
    canvas.drawCircle(
      Offset(cx + 5, cy - 2),
      2.6,
      Paint()..color = AppColors.gold,
    );
    canvas.drawCircle(Offset(cx, cy - 8), 2.2, Paint()..color = _bulbBlue);
  }

  @override
  bool shouldRepaint(_GarlandPainter oldDelegate) => false;
}

/// Un confetti du bandeau Colis : position, couleur, forme, et nombres
/// **entiers** de cycles de rotation/dérive (boucle sans saut).
class _Confetto {
  _Confetto({
    required this.x,
    required this.y,
    required this.color,
    required this.isDot,
    required this.baseAngle,
    required this.spinCycles,
    required this.driftCycles,
    required this.driftAmp,
    required this.phase,
    required this.length,
  });

  factory _Confetto.random(math.Random r) {
    return _Confetto(
      x: r.nextDouble(),
      y: 0.3 + r.nextDouble() * 0.5,
      color: _bulbPalette[r.nextInt(_bulbPalette.length)],
      isDot: r.nextDouble() < 0.3,
      baseAngle: r.nextDouble() * math.pi,
      spinCycles: 1 + r.nextInt(2),
      driftCycles: 1 + r.nextInt(2),
      driftAmp: 2 + r.nextDouble() * 4,
      phase: r.nextDouble(),
      length: 4.5 + r.nextDouble() * 2.5,
    );
  }

  final double x;
  final double y;
  final Color color;
  final bool isDot;
  final double baseAngle;
  final int spinCycles;
  final int driftCycles;
  final double driftAmp;
  final double phase;
  final double length;
}

/// Une étincelle de feu d'artifice du bandeau Colis : position fixe, couleur,
/// et pulsation de taille/opacité.
class _Sparkle {
  _Sparkle({
    required this.x,
    required this.y,
    required this.color,
    required this.cycles,
    required this.phase,
  });

  final double x;
  final double y;
  final Color color;
  final int cycles;
  final double phase;
}

/// Peint le bandeau festif de l'onglet Colis : confettis qui tournoient et
/// dérivent, étincelles qui scintillent.
class _ColisBandPainter extends CustomPainter {
  _ColisBandPainter({
    required this.progress,
    required this.confetti,
    required this.sparkles,
  }) : super(repaint: progress);

  final Animation<double> progress;
  final List<_Confetto> confetti;
  final List<_Sparkle> sparkles;

  static const double _twoPi = math.pi * 2;

  @override
  void paint(Canvas canvas, Size size) {
    final t = progress.value;
    final w = size.width;
    final h = size.height;

    final p = Paint();
    for (final c in confetti) {
      final drift =
          c.driftAmp * math.sin(_twoPi * (t * c.driftCycles + c.phase));
      final angle = c.baseAngle + _twoPi * (t * c.spinCycles);
      p.color = c.color;
      canvas.save();
      canvas.translate(c.x * w, c.y * h + drift);
      canvas.rotate(angle);
      if (c.isDot) {
        canvas.drawCircle(Offset.zero, 1.7, p);
      } else {
        canvas.drawRRect(
          RRect.fromRectAndRadius(
            Rect.fromCenter(center: Offset.zero, width: 2.6, height: c.length),
            const Radius.circular(1),
          ),
          p,
        );
      }
      canvas.restore();
    }

    for (final sp in sparkles) {
      final tw = 0.5 + 0.5 * math.sin(_twoPi * (t * sp.cycles + sp.phase));
      _drawSparkle(
        canvas,
        Offset(sp.x * w, sp.y * h),
        4 + tw * 5,
        sp.color.withValues(alpha: 0.35 + tw * 0.6),
      );
    }
  }

  void _drawSparkle(Canvas canvas, Offset c, double r, Color color) {
    final paint = Paint()
      ..color = color
      ..style = PaintingStyle.stroke
      ..strokeWidth = 1.4
      ..strokeCap = StrokeCap.round;
    canvas.drawLine(c.translate(-r, 0), c.translate(r, 0), paint);
    canvas.drawLine(c.translate(0, -r), c.translate(0, r), paint);
    final d = r * 0.5;
    paint.strokeWidth = 0.9;
    canvas.drawLine(c.translate(-d, -d), c.translate(d, d), paint);
    canvas.drawLine(c.translate(-d, d), c.translate(d, -d), paint);
  }

  @override
  bool shouldRepaint(_ColisBandPainter oldDelegate) => false;
}

/// Peint le décor de la carte « Votre colis, toujours à portée » : un ruban
/// rouge drapé sur le haut de la carte (rogné à ses coins arrondis) et un nœud
/// doré centré qui dépasse vers le haut.
class _ColisCardDecorPainter extends CustomPainter {
  _ColisCardDecorPainter({required this.cornerRadius});

  final double cornerRadius;

  @override
  void paint(Canvas canvas, Size size) {
    final w = size.width;

    // Ruban rouge, rogné à la silhouette haute de la carte (le décor est
    // posé pile sur le haut de la carte : y = 0 y est le bord supérieur).
    final cardShape = RRect.fromRectAndCorners(
      Rect.fromLTWH(0, 0, w, size.height),
      topLeft: Radius.circular(cornerRadius),
      topRight: Radius.circular(cornerRadius),
    );
    canvas.save();
    canvas.clipRRect(cardShape);
    canvas.drawRect(Rect.fromLTWH(0, 0, w, 16), Paint()..color = _ribbonRed);
    canvas.drawRect(
      Rect.fromLTWH(0, 14, w, 2),
      Paint()..color = _ribbonRedDark,
    );
    // Le nœud repose sur le ruban, boucles vers le haut, pans qui retombent.
    _drawBow(canvas, Offset(w / 2, 13));
    canvas.restore();
  }

  void _drawBow(Canvas canvas, Offset c) {
    final fill = Paint()..color = AppColors.gold;
    final stroke = Paint()
      ..color = _bowGoldDark
      ..style = PaintingStyle.stroke
      ..strokeWidth = 1.1;

    final tails = Path()
      ..moveTo(c.dx - 1, c.dy + 2)
      ..lineTo(c.dx - 9, c.dy + 16)
      ..lineTo(c.dx - 3, c.dy + 13)
      ..close()
      ..moveTo(c.dx + 1, c.dy + 2)
      ..lineTo(c.dx + 9, c.dy + 16)
      ..lineTo(c.dx + 3, c.dy + 13)
      ..close();
    canvas.drawPath(tails, fill);
    canvas.drawPath(tails, stroke);

    final left = Path()
      ..moveTo(c.dx, c.dy)
      ..quadraticBezierTo(c.dx - 20, c.dy - 12, c.dx - 16, c.dy - 1)
      ..quadraticBezierTo(c.dx - 14, c.dy + 6, c.dx, c.dy)
      ..close();
    final right = Path()
      ..moveTo(c.dx, c.dy)
      ..quadraticBezierTo(c.dx + 20, c.dy - 12, c.dx + 16, c.dy - 1)
      ..quadraticBezierTo(c.dx + 14, c.dy + 6, c.dx, c.dy)
      ..close();
    canvas.drawPath(left, fill);
    canvas.drawPath(left, stroke);
    canvas.drawPath(right, fill);
    canvas.drawPath(right, stroke);

    final knot = RRect.fromRectAndRadius(
      Rect.fromCenter(center: c, width: 8, height: 9),
      const Radius.circular(3),
    );
    canvas.drawRRect(knot, fill);
    canvas.drawRRect(knot, stroke);
  }

  @override
  bool shouldRepaint(_ColisCardDecorPainter oldDelegate) =>
      oldDelegate.cornerRadius != cornerRadius;
}

// Accents festifs des décors vectoriels (étincelles, ruban-cadeau du bouton).
const Color _bulbGreenLit = Color(0xFF0E6B45);
const Color _ribbonGoldLine = Color(0xFFFFD873);
const Color _bowRedDark = Color(0xFF7D1F19);

/// Dessine un petit sapin décoré (fanes vertes, trois boules rouge/or/baie et
/// deux reflets) centré sur [at], à l'échelle [scale]. Repris tel quel du motif
/// récurrent de la maquette (coin de carte, bouton, bloc de vœux).
void _drawFirSprig(Canvas canvas, Offset at, double scale) {
  canvas.save();
  canvas.translate(at.dx, at.dy);
  canvas.scale(scale);

  final green1 = Paint()..color = KoraFestive.sapin; // 2FA56F
  final green2 = Paint()..color = _wireColor; // 1C7A52
  final stem = Paint()
    ..style = PaintingStyle.stroke
    ..strokeWidth = 0.8
    ..color = _socketColor;

  Path fan(
    double q1x,
    double q1y,
    double q2x,
    double q2y,
    double q3x,
    double q3y,
  ) => Path()
    ..moveTo(0, 0)
    ..quadraticBezierTo(q1x, q1y, q2x, q2y)
    ..quadraticBezierTo(q3x, q3y, 0, 0)
    ..close();

  // Les stems d'abord (sous les fanes), puis les fanes, puis les boules.
  for (final t in const [
    [-23.5, -5.0],
    [-18.4, -15.4],
    [-9.0, -22.3],
    [9.0, -22.3],
    [18.4, -15.4],
    [23.5, -5.0],
    [-18.5, 5.0],
    [18.5, 5.0],
  ]) {
    canvas.drawLine(Offset.zero, Offset(t[0], t[1]), stem);
  }

  canvas.drawPath(fan(-13.5, -8.5, -29.3, -6.2, -15.8, 2.3), green1);
  canvas.drawPath(fan(-8, -13.9, -23, -19.3, -15, -5.4), green2);
  canvas.drawPath(fan(-0.5, -16, -11.2, -27.8, -10.7, -11.8), green1);
  canvas.drawPath(fan(10.7, -11.8, 11.2, -27.8, 0.5, -16), green2);
  canvas.drawPath(fan(15, -5.4, 23, -19.3, 8, -13.9), green1);
  canvas.drawPath(fan(15.8, 2.3, 29.3, -6.2, 13.5, -8.5), green2);
  canvas.drawPath(fan(-13, -2.2, -23.2, 6.2, -10.2, 8.4), green2);
  canvas.drawPath(fan(10.2, 8.4, 23.2, 6.2, 13, -2.2), green2);

  canvas.drawCircle(const Offset(-7, 2), 6, Paint()..color = KoraFestive.berry);
  canvas.drawCircle(const Offset(6, 4), 6.5, Paint()..color = AppColors.gold);
  canvas.drawCircle(const Offset(0, -7), 5, Paint()..color = _ribbonRed);
  canvas.drawCircle(
    const Offset(-9, 0),
    1.5,
    Paint()..color = AppColors.white.withValues(alpha: 0.7),
  );
  canvas.drawCircle(
    const Offset(4, 2),
    1.5,
    Paint()..color = AppColors.white.withValues(alpha: 0.8),
  );

  canvas.restore();
}

/// Décor festif de la carte « Nouvel envoi » de l'onglet Colis (concept
/// « Cadeaux et feux ») : des confettis multicolores et un petit badge
/// « 2027 » incliné, posés sur la moitié droite du bouton doré (le libellé
/// reste lisible à gauche). À superposer en `Positioned.fill` DERRIÈRE le
/// contenu (`IgnorePointer`), rogné aux coins de la carte.
class KoraFestiveNewShipmentDecor extends StatelessWidget {
  const KoraFestiveNewShipmentDecor({super.key});

  @override
  Widget build(BuildContext context) {
    return const ExcludeSemantics(
      child: RepaintBoundary(
        child: CustomPaint(
          painter: _NewShipmentDecorPainter(),
          size: Size.infinite,
        ),
      ),
    );
  }
}

class _NewShipmentDecorPainter extends CustomPainter {
  const _NewShipmentDecorPainter();

  /// (x, y, couleur, estPoint) des confettis, repère de la maquette (bouton
  /// 324×62, décor sur la moitié droite x≈208..288).
  static const List<(double, double, int, bool)> _confetti = [
    (216.6, 6.7, 0, false),
    (226.7, 6.5, 1, false),
    (246.1, 11.6, 3, true),
    (255.4, 7.6, 2, false),
    (261.0, 7.2, 0, false),
    (271.4, 12.5, 1, true),
    (222.2, 50.5, 0, false),
    (239.6, 50.4, 1, false),
    (240.8, 48.8, 3, true),
    (266.1, 49.9, 2, false),
    (268.3, 48.8, 0, false),
  ];

  /// Angle (radians) de chaque confetti-trait, dans l'ordre de [_confetti].
  static const List<double> _angles = [
    1.24,
    1.26,
    0,
    1.68,
    0.33,
    0,
    2.50,
    2.90,
    0,
    2.83,
    0.77,
  ];

  @override
  void paint(Canvas canvas, Size size) {
    final s = size.width / 324;
    canvas.save();
    canvas.scale(s);

    final stroke = Paint()
      ..strokeWidth = 2.6
      ..strokeCap = StrokeCap.round;
    for (var i = 0; i < _confetti.length; i++) {
      final (x, y, c, isDot) = _confetti[i];
      final color = _bulbPalette[c];
      if (isDot) {
        canvas.drawCircle(Offset(x, y), 1.6, Paint()..color = color);
      } else {
        final a = _angles[i];
        final dx = math.cos(a) * 3.2;
        final dy = math.sin(a) * 3.2;
        stroke.color = color;
        canvas.drawLine(Offset(x - dx, y - dy), Offset(x + dx, y + dy), stroke);
      }
    }

    // Le badge « 2027 » navy, légèrement incliné, au centre du décor.
    final tp = TextPainter(
      text: const TextSpan(
        text: '2027',
        style: TextStyle(
          color: AppColors.kora,
          fontSize: 18,
          fontWeight: FontWeight.w800,
          height: 1,
        ),
      ),
      textDirection: TextDirection.ltr,
    )..layout();
    canvas.save();
    canvas.translate(248, 32);
    canvas.rotate(-7 * math.pi / 180);
    tp.paint(canvas, Offset(-tp.width / 2, -tp.height / 2));
    canvas.restore();

    canvas.restore();
  }

  @override
  bool shouldRepaint(_NewShipmentDecorPainter oldDelegate) => false;
}

/// Scène de nuit festive « En route vers 2027 » (concept 2) à poser en fond
/// d'un en-tête navy (parcours Réservation : choix de ville, liste des
/// départs). Ciel étoilé, feux d'artifice, skyline enneigée et petit panneau
/// « 2027 ». Purement décoratif → exclu de la sémantique ; à superposer en
/// `Positioned.fill` sur un fond navy, le texte de l'en-tête par-dessus.
class KoraFestiveTravelScene extends StatefulWidget {
  const KoraFestiveTravelScene({
    super.key,
    this.scenery = false,
    this.compact = false,
  });

  /// Ajoute au sol un **gros bus enguirlandé** centré et des **sapins** (comme
  /// la grande card « Belle route vers 2027 » de la maquette Recharger).
  /// Laissé à `false` pour les en-têtes pleins cadres (ciel + skyline +
  /// panneau 2027 seuls).
  final bool scenery;

  /// Variante **en-tête** (maquette « D'où partez-vous ? », concept 2) : une
  /// rangée de décor posée sur la ligne de sol — un **petit** bus festif à
  /// gauche, trois sapins — qui tient dans la bande basse sans monter sur le
  /// titre. Prioritaire sur [scenery].
  final bool compact;

  @override
  State<KoraFestiveTravelScene> createState() => _KoraFestiveTravelSceneState();
}

class _KoraFestiveTravelSceneState extends State<KoraFestiveTravelScene>
    with SingleTickerProviderStateMixin {
  late final AnimationController _controller;

  @override
  void initState() {
    super.initState();
    // Boucle lente : le scintillement des étoiles et l'éclatement décalé des
    // trois feux d'artifice tiennent sur des cycles entiers (pas de saut).
    _controller = AnimationController(
      vsync: this,
      duration: const Duration(milliseconds: 5200),
    )..repeat();
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return ExcludeSemantics(
      child: RepaintBoundary(
        child: CustomPaint(
          painter: _TravelScenePainter(
            _controller,
            scenery: widget.scenery,
            compact: widget.compact,
          ),
          size: Size.infinite,
        ),
      ),
    );
  }
}

const Color _skylineNavy = Color(0xFF07306B);
const Color _skyBand = Color(0xFF0A3F8A);

class _TravelScenePainter extends CustomPainter {
  _TravelScenePainter(
    this.progress, {
    this.scenery = false,
    this.compact = false,
  }) : super(repaint: progress);

  final Animation<double> progress;

  /// Dessine le gros bus enguirlandé centré + les sapins au sol (card-vœu
  /// Recharger).
  final bool scenery;

  /// Variante en-tête : petit bus festif à gauche + trois sapins sur la ligne
  /// de sol (maquette « D'où partez-vous ? »).
  final bool compact;

  /// (x, y) relatifs des étoiles (ciel = partie haute).
  static const List<(double, double, double)> _stars = [
    (0.02, 0.18, 1.2),
    (0.09, 0.42, 1.0),
    (0.14, 0.12, 0.9),
    (0.21, 0.58, 1.1),
    (0.34, 0.22, 1.3),
    (0.40, 0.08, 1.0),
    (0.48, 0.36, 1.1),
    (0.56, 0.14, 0.9),
    (0.63, 0.50, 1.0),
    (0.70, 0.10, 1.2),
    (0.84, 0.30, 1.1),
    (0.91, 0.12, 0.9),
    (0.95, 0.46, 1.0),
    (0.27, 0.06, 0.8),
  ];

  @override
  void paint(Canvas canvas, Size size) {
    final w = size.width;
    final h = size.height;
    final t = progress.value;

    // Voile navy clair sur la moitié basse (horizon de nuit).
    canvas.drawRect(
      Rect.fromLTWH(0, h * 0.52, w, h * 0.48),
      Paint()..color = _skyBand.withValues(alpha: 0.32),
    );

    // Étoiles qui scintillent : chaque étoile a sa phase, deux cycles par
    // boucle (entier → raccord sans saut), taille qui respire légèrement.
    final starPaint = Paint();
    for (var i = 0; i < _stars.length; i++) {
      final (x, y, r) = _stars[i];
      final phase = i / _stars.length;
      final tw = 0.5 + 0.5 * math.sin(2 * math.pi * (2 * t + phase));
      final a = ((0.3 + 0.5 * r / 1.3) * (0.35 + 0.65 * tw)).clamp(0.0, 1.0);
      starPaint.color = AppColors.white.withValues(alpha: a);
      canvas.drawCircle(Offset(x * w, y * h), r * (0.8 + 0.35 * tw), starPaint);
    }

    // Trois feux d'artifice qui éclatent à tour de rôle (phases décalées) :
    // la gerbe grandit et s'estompe, puis repart.
    _firework(canvas, Offset(w * 0.80, h * 0.30), 18, AppColors.gold, t % 1.0);
    _firework(
      canvas,
      Offset(w * 0.60, h * 0.22),
      13,
      AppColors.white,
      (t + 0.33) % 1.0,
    );
    _firework(
      canvas,
      Offset(w * 0.90, h * 0.44),
      11,
      KoraFestive.berry,
      (t + 0.66) % 1.0,
    );

    // Skyline enneigée : une silhouette ondulée + quelques immeubles.
    final skyline = Path()
      ..moveTo(0, h)
      ..lineTo(0, h * 0.82)
      ..quadraticBezierTo(w * 0.25, h * 0.74, w * 0.5, h * 0.80)
      ..quadraticBezierTo(w * 0.75, h * 0.86, w, h * 0.78)
      ..lineTo(w, h)
      ..close();
    canvas.drawPath(skyline, Paint()..color = _skylineNavy);
    final building = Paint()..color = _skylineNavy;
    for (final (bx, bw, bh) in const [
      (0.30, 0.05, 0.16),
      (0.37, 0.06, 0.22),
      (0.45, 0.04, 0.13),
    ]) {
      canvas.drawRect(
        Rect.fromLTWH(w * bx, h * (0.82 - bh), w * bw, h * bh),
        building,
      );
    }
    // Fenêtres dorées.
    final win = Paint()..color = AppColors.gold.withValues(alpha: 0.85);
    for (final (fx, fy) in const [
      (0.385, 0.66),
      (0.385, 0.72),
      (0.315, 0.72),
    ]) {
      canvas.drawRect(Rect.fromLTWH(w * fx, h * fy, 2.4, 3), win);
    }

    // Liséré doré au sol.
    canvas.drawLine(
      Offset(0, h - 2),
      Offset(w, h - 2),
      Paint()
        ..color = AppColors.gold
        ..strokeWidth = 2,
    );

    // Décor au sol.
    if (compact) {
      // En-tête (maquette concept 2) : trois sapins + un petit bus festif à
      // gauche, posés sur la ligne de sol, bien sous le titre.
      final g = h - 2;
      _tree(canvas, w * 0.09, g, 30);
      _tree(canvas, w * 0.50, g, 25);
      _tree(canvas, w * 0.72, g, 30);
      _bus(canvas, w * 0.035, g, 46);
    } else if (scenery) {
      // Grande card-vœu « Belle route vers 2027 » : gros bus centré + sapins.
      _tree(canvas, w * 0.15, h - 2, h * 0.44);
      _tree(canvas, w * 0.66, h - 2, h * 0.38);
      final bw = ((h - 2) * 0.52).clamp(48.0, 92.0);
      _bus(canvas, w * 0.42 - bw / 2, h - 2, bw);
    }

    // Petit panneau « 2027 » (poteau + plaque dorée), en bas à droite.
    final signCx = w - 34;
    final signCy = h - 30;
    canvas.drawLine(
      Offset(signCx, signCy),
      Offset(signCx, h - 2),
      Paint()
        ..color = const Color(0xFFC9D3E2)
        ..strokeWidth = 2,
    );
    final plate = RRect.fromRectAndRadius(
      Rect.fromCenter(center: Offset(signCx, signCy), width: 44, height: 20),
      const Radius.circular(4),
    );
    canvas.drawRRect(plate, Paint()..color = AppColors.gold);
    final tp = TextPainter(
      text: const TextSpan(
        text: '2027',
        style: TextStyle(
          color: AppColors.kora,
          fontSize: 12,
          fontWeight: FontWeight.w800,
          height: 1,
        ),
      ),
      textDirection: TextDirection.ltr,
    )..layout();
    tp.paint(canvas, Offset(signCx - tp.width / 2, signCy - tp.height / 2));
  }

  /// Un petit sapin de Noël posé sur la ligne de sol en [baseY], centré en
  /// [cx], de hauteur [th] : deux triangles verts, une étoile dorée au sommet
  /// et quelques boules.
  void _tree(Canvas canvas, double cx, double baseY, double th) {
    final tw = th * 0.72;
    canvas.drawRect(
      Rect.fromCenter(
        center: Offset(cx, baseY - th * 0.05),
        width: th * 0.12,
        height: th * 0.12,
      ),
      Paint()..color = const Color(0xFF7A5230),
    );
    final sapin = Paint()..color = KoraFestive.sapin;
    Path tri(double topY, double midY, double hw) => Path()
      ..moveTo(cx, topY)
      ..lineTo(cx - hw, midY)
      ..lineTo(cx + hw, midY)
      ..close();
    canvas.drawPath(tri(baseY - th * 0.62, baseY - th * 0.12, tw * 0.6), sapin);
    canvas.drawPath(tri(baseY - th, baseY - th * 0.45, tw * 0.5), sapin);
    canvas.drawCircle(
      Offset(cx, baseY - th - th * 0.04),
      th * 0.08,
      Paint()..color = AppColors.gold,
    );
    canvas.drawCircle(
      Offset(cx - tw * 0.18, baseY - th * 0.24),
      1.3,
      Paint()..color = KoraFestive.berry,
    );
    canvas.drawCircle(
      Offset(cx + tw * 0.16, baseY - th * 0.34),
      1.3,
      Paint()..color = AppColors.gold,
    );
  }

  /// Le petit bus KORA enguirlandé posé sur la ligne de sol en [baseY] : carrosserie
  /// blanche, cabine bleutée, fenêtres dorées, roues, cadeaux sur le toit et
  /// guirlande dorée (reprend le bus de la maquette).
  void _bus(Canvas canvas, double left, double baseY, double busW) {
    final busH = busW * 0.42;
    final cx = left + busW / 2;
    final top = baseY - busH - busW * 0.07;
    final radius = Radius.circular(busH * 0.28);

    canvas.drawRRect(
      RRect.fromRectAndRadius(Rect.fromLTWH(left, top, busW, busH), radius),
      Paint()..color = AppColors.white,
    );
    canvas.drawRRect(
      RRect.fromRectAndCorners(
        Rect.fromLTWH(left + busW * 0.72, top, busW * 0.28, busH),
        topRight: radius,
        bottomRight: radius,
      ),
      Paint()..color = const Color(0xFFBFE0FF),
    );
    final win = Paint()..color = AppColors.gold.withValues(alpha: 0.9);
    final wy = top + busH * 0.3;
    for (var i = 0; i < 4; i++) {
      canvas.drawRRect(
        RRect.fromRectAndRadius(
          Rect.fromLTWH(
            left + busW * (0.09 + 0.16 * i),
            wy,
            busW * 0.11,
            busH * 0.26,
          ),
          const Radius.circular(1.5),
        ),
        win,
      );
    }
    final wheel = Paint()..color = const Color(0xFF0B1B33);
    final wr = busH * 0.2;
    canvas.drawCircle(Offset(left + busW * 0.26, baseY), wr, wheel);
    canvas.drawCircle(Offset(left + busW * 0.74, baseY), wr, wheel);
    const gifts = [KoraFestive.berry, AppColors.gold, KoraFestive.sapin];
    final giftW = busW * 0.14;
    for (var i = 0; i < 3; i++) {
      canvas.drawRect(
        Rect.fromLTWH(
          left + busW * (0.16 + 0.2 * i),
          top - giftW * 0.9,
          giftW,
          giftW * 0.9,
        ),
        Paint()..color = gifts[i],
      );
    }
    final garland = Path()..moveTo(left + 2, top + busH * 0.1);
    garland.quadraticBezierTo(
      cx,
      top + busH * 0.24,
      left + busW - 2,
      top + busH * 0.1,
    );
    canvas.drawPath(
      garland,
      Paint()
        ..color = AppColors.gold
        ..strokeWidth = 1
        ..style = PaintingStyle.stroke,
    );
  }

  /// Un feu d'artifice à l'instant [localT] (0→1 sur un éclat) : la gerbe
  /// grandit (easeOut) pendant que l'ensemble s'estompe, puis se rallume.
  void _firework(
    Canvas canvas,
    Offset c,
    double r,
    Color color,
    double localT,
  ) {
    final grow = 0.3 + 0.7 * Curves.easeOut.transform(localT);
    // Montée rapide de l'éclat puis fondu progressif.
    final alpha = (localT < 0.12 ? localT / 0.12 : 1.0 - (localT - 0.12) / 0.88)
        .clamp(0.0, 1.0);
    final rr = r * grow;
    final line = Paint()
      ..color = color.withValues(alpha: 0.85 * alpha)
      ..strokeWidth = 1
      ..strokeCap = StrokeCap.round;
    final tip = Paint()..color = color.withValues(alpha: alpha);
    for (var i = 0; i < 12; i++) {
      final a = i * math.pi / 6;
      final inner = Offset(
        c.dx + math.cos(a) * rr * 0.45,
        c.dy + math.sin(a) * rr * 0.45,
      );
      final outer = Offset(c.dx + math.cos(a) * rr, c.dy + math.sin(a) * rr);
      canvas.drawLine(inner, outer, line);
      canvas.drawCircle(outer, 1.1 * alpha, tip);
    }
  }

  @override
  bool shouldRepaint(_TravelScenePainter oldDelegate) =>
      oldDelegate.progress != progress;
}

/// Carte-vœu festive « En route vers 2027 » (concept 2) : une card navy qui
/// porte la [KoraFestiveTravelScene] animée (étoiles, feux, bus enguirlandé,
/// panneau 2027) et un vœu en haut à gauche. Reprend la grande card du bas de
/// la maquette « Recharger » (« Belle route vers 2027 »). Le libellé est passé
/// par l'app : le design-system ne connaît pas la localisation.
class KoraFestiveGreetingSceneCard extends StatelessWidget {
  const KoraFestiveGreetingSceneCard({super.key, required this.greeting});

  /// Le vœu affiché en haut (ex. « Belle route vers 2027 »).
  final String greeting;

  @override
  Widget build(BuildContext context) {
    return ClipRRect(
      borderRadius: BorderRadius.circular(20),
      child: AspectRatio(
        aspectRatio: 324 / 140,
        child: DecoratedBox(
          decoration: const BoxDecoration(color: AppColors.kora),
          child: Stack(
            children: [
              const Positioned.fill(
                child: KoraFestiveTravelScene(scenery: true),
              ),
              Positioned(
                left: 16,
                right: 16,
                top: 12,
                child: Text(
                  greeting,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(
                    color: AppColors.white,
                    fontSize: 14.5,
                    fontWeight: FontWeight.w800,
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// Décor festif « En route vers 2027 » (concept 2) de la **card navy du
/// détail d'un départ** (celle qui porte « N places restantes »), repris de la
/// maquette : étoiles dans le ciel de la card, traînée dorée en diagonale et
/// deux grappes d'étincelles (or/blanc + rouge) en haut à droite. À superposer
/// en `Positioned.fill` DERRIÈRE le contenu de la card ; purement décoratif.
class KoraFestiveTripCardDecor extends StatelessWidget {
  const KoraFestiveTripCardDecor({super.key, this.streak = true});

  /// Dessine la traînée dorée en diagonale. À mettre à `false` quand la card
  /// porte déjà son propre biseau doré (card du solde Wallet) : sinon deux
  /// diagonales se superposent et surchargent la card.
  final bool streak;

  @override
  Widget build(BuildContext context) {
    return ExcludeSemantics(
      child: RepaintBoundary(
        child: CustomPaint(
          painter: _TripCardDecorPainter(streak: streak),
          size: Size.infinite,
        ),
      ),
    );
  }
}

class _TripCardDecorPainter extends CustomPainter {
  const _TripCardDecorPainter({this.streak = true});

  final bool streak;

  /// (x, y, r) relatifs des étoiles — cantonnées à droite pour ne pas gêner
  /// le texte aligné à gauche.
  static const List<(double, double, double)> _stars = [
    (0.60, 0.30, 1.1),
    (0.68, 0.48, 1.0),
    (0.73, 0.24, 0.9),
    (0.80, 0.56, 1.1),
    (0.86, 0.34, 1.0),
    (0.90, 0.20, 0.9),
    (0.95, 0.50, 1.1),
    (0.66, 0.62, 0.9),
    (0.98, 0.30, 1.0),
  ];

  @override
  void paint(Canvas canvas, Size size) {
    final w = size.width;
    final h = size.height;

    // Traînée dorée en diagonale (coin bas-droit → haut-droit).
    if (streak) {
      canvas.drawLine(
        Offset(w * 0.64, h),
        Offset(w, h * 0.62),
        Paint()
          ..color = AppColors.gold.withValues(alpha: 0.85)
          ..strokeWidth = 3
          ..strokeCap = StrokeCap.round,
      );
    }

    // Étoiles.
    final star = Paint();
    for (final (x, y, r) in _stars) {
      star.color = AppColors.white.withValues(alpha: 0.4 + 0.4 * r / 1.1);
      canvas.drawCircle(Offset(x * w, y * h), r, star);
    }

    // Deux grappes d'étincelles (or/blanc, puis rouge) en haut à droite.
    _spark(canvas, Offset(w * 0.56, h * 0.70), 11, AppColors.gold);
    _spark(canvas, Offset(w * 0.61, h * 0.80), 8, KoraFestive.berry);
  }

  void _spark(Canvas canvas, Offset c, double r, Color color) {
    final line = Paint()
      ..color = color.withValues(alpha: 0.8)
      ..strokeWidth = 1
      ..strokeCap = StrokeCap.round;
    final tip = Paint()..color = color;
    for (var i = 0; i < 12; i++) {
      final a = i * math.pi / 6;
      final inner = Offset(
        c.dx + math.cos(a) * r * 0.45,
        c.dy + math.sin(a) * r * 0.45,
      );
      final outer = Offset(c.dx + math.cos(a) * r, c.dy + math.sin(a) * r);
      canvas.drawLine(inner, outer, line);
      canvas.drawCircle(outer, 1, tip);
    }
  }

  @override
  bool shouldRepaint(_TripCardDecorPainter oldDelegate) =>
      oldDelegate.streak != streak;
}

/// Décor festif « Guirlande » (concept 1) de la **grande card du solde Wallet**
/// (« Solde Cash & crédits »), repris de la maquette : un chapelet de **boules
/// de Noël** (rouge/blanc/vert) enfilées le long du biseau doré de la card, et
/// une **branche de houx** (feuilles vertes + baies rouge/or) dans le coin haut
/// droit. À superposer en `Positioned.fill` PAR-DESSUS la [WalletBalanceCard]
/// (dans un `ClipRRect` de rayon 26) ; purement décoratif. Ne redessine pas le
/// biseau : la card porte déjà le sien.
class KoraFestiveWalletCardDecor extends StatelessWidget {
  const KoraFestiveWalletCardDecor({super.key});

  @override
  Widget build(BuildContext context) {
    return ExcludeSemantics(
      child: RepaintBoundary(
        child: CustomPaint(
          painter: const _WalletCardDecorPainter(),
          size: Size.infinite,
        ),
      ),
    );
  }
}

class _WalletCardDecorPainter extends CustomPainter {
  const _WalletCardDecorPainter();

  /// (x, y, couleur) des boules le long du biseau, en coordonnées de la
  /// maquette (card 324×192), de bas-gauche vers haut-droite.
  static const List<(double, double, Color)> _baubles = [
    (186.3, 185.1, KoraFestive.berry),
    (207.8, 173.6, AppColors.white),
    (229.3, 162.1, KoraFestive.sapin),
    (250.8, 150.5, KoraFestive.berry),
    (272.3, 139.0, AppColors.white),
    (293.9, 127.5, KoraFestive.sapin),
    (315.4, 116.0, KoraFestive.berry),
  ];

  @override
  void paint(Canvas canvas, Size size) {
    final sx = size.width / 324;
    final sy = size.height / 192;

    // Boules : halo translucide + cœur plein cerclé de navy.
    final navy = Paint()
      ..color = AppColors.kora
      ..style = PaintingStyle.stroke
      ..strokeWidth = 0.8 * sx;
    for (final (x, y, color) in _baubles) {
      final c = Offset(x * sx, y * sy);
      canvas.drawCircle(
        c,
        7 * sx,
        Paint()..color = color.withValues(alpha: 0.25),
      );
      canvas.drawCircle(c, 3.4 * sx, Paint()..color = color);
      canvas.drawCircle(c, 3.4 * sx, navy);
    }

    // Branche de houx dans le coin haut droit (translate 262,62, scale 1.1).
    canvas.save();
    canvas.translate(262 * sx, 62 * sy);
    canvas.scale(sx * 1.1);
    _holly(canvas);
    canvas.restore();
  }

  void _holly(Canvas canvas) {
    final sapin = Paint()..color = KoraFestive.sapin;
    final sapinDark = Paint()..color = const Color(0xFF1C7A52);
    final vein = Paint()
      ..color = const Color(0xFF0E5C3B)
      ..style = PaintingStyle.stroke
      ..strokeWidth = 0.8;

    Path leaf(
      double c1x,
      double c1y,
      double ex,
      double ey,
      double c2x,
      double c2y,
    ) => Path()
      ..moveTo(0, 0)
      ..quadraticBezierTo(c1x, c1y, ex, ey)
      ..quadraticBezierTo(c2x, c2y, 0, 0);

    canvas.drawPath(leaf(-13.5, -8.5, -29.3, -6.2, -15.8, 2.3), sapin);
    canvas.drawPath(leaf(-8, -13.9, -23, -19.3, -15, -5.4), sapinDark);
    canvas.drawPath(leaf(-0.5, -16, -11.2, -27.8, -10.7, -11.8), sapin);
    canvas.drawPath(leaf(10.7, -11.8, 11.2, -27.8, 0.5, -16), sapinDark);
    canvas.drawPath(leaf(15, -5.4, 23, -19.3, 8, -13.9), sapin);
    canvas.drawPath(leaf(15.8, 2.3, 29.3, -6.2, 13.5, -8.5), sapinDark);
    canvas.drawPath(leaf(-13, -2.2, -23.2, 6.2, -10.2, 8.4), sapinDark);
    canvas.drawPath(leaf(10.2, 8.4, 23.2, 6.2, 13, -2.2), sapinDark);

    for (final (ex, ey) in const [
      (-23.5, -5.0),
      (-18.4, -15.4),
      (-9.0, -22.3),
      (9.0, -22.3),
      (18.4, -15.4),
      (23.5, -5.0),
      (-18.5, 5.0),
      (18.5, 5.0),
    ]) {
      canvas.drawLine(Offset.zero, Offset(ex, ey), vein);
    }

    canvas.drawCircle(
      const Offset(-7, 2),
      6,
      Paint()..color = KoraFestive.berry,
    );
    canvas.drawCircle(const Offset(6, 4), 6.5, Paint()..color = AppColors.gold);
    canvas.drawCircle(
      const Offset(0, -7),
      5,
      Paint()..color = const Color(0xFFB8352E),
    );
    canvas.drawCircle(
      const Offset(-9, 0),
      1.5,
      Paint()..color = AppColors.white.withValues(alpha: 0.7),
    );
    canvas.drawCircle(
      const Offset(4, 2),
      1.5,
      Paint()..color = AppColors.white.withValues(alpha: 0.8),
    );
  }

  @override
  bool shouldRepaint(_WalletCardDecorPainter oldDelegate) => false;
}

/// Décor festif « Cadeaux et feux » (concept 3) des **cards navy** du parcours
/// de paiement (card « KORA classique » du récapitulatif, card « Montant à
/// payer » du moyen de paiement), repris de la maquette : un **bandeau rouge**
/// surmonté d'un **liseré doré** en haut, une **traînée dorée** en diagonale en
/// bas à droite, un **« 2027 » incliné entouré de confettis** sur la droite, et
/// un **nœud-cadeau doré** posé sur le bord haut. À superposer en
/// `Positioned.fill` PAR-DESSUS la `KoraCard` navy, dans un `ClipRRect` de rayon
/// [AppRadius.lg] (20). Purement décoratif.
///
/// [bowXFraction] place le nœud-cadeau (fraction de la largeur) et
/// [yearYFraction] le bloc « 2027 » + confettis (fraction de la hauteur), car
/// leur position varie d'une card à l'autre dans la maquette.
class KoraFestiveGiftCardDecor extends StatelessWidget {
  const KoraFestiveGiftCardDecor({
    super.key,
    this.bowXFraction = 0.5,
    this.yearYFraction = 0.5,
  });

  final double bowXFraction;
  final double yearYFraction;

  @override
  Widget build(BuildContext context) {
    return ExcludeSemantics(
      child: RepaintBoundary(
        child: CustomPaint(
          painter: _GiftCardDecorPainter(bowXFraction, yearYFraction),
          size: Size.infinite,
        ),
      ),
    );
  }
}

class _GiftCardDecorPainter extends CustomPainter {
  const _GiftCardDecorPainter(this.bowXFraction, this.yearYFraction);

  final double bowXFraction;
  final double yearYFraction;

  static const Color _berryBand = Color(0xFFB8352E);
  static const Color _bowStroke = Color(0xFFC98A00);

  @override
  void paint(Canvas canvas, Size size) {
    final w = size.width;
    final h = size.height;
    final sx = w / 324;

    // Bandeau rouge + liseré doré en haut.
    canvas.drawRect(
      Rect.fromLTWH(0, 0, w, 7 * sx),
      Paint()..color = _berryBand,
    );
    canvas.drawLine(
      Offset(0, 7 * sx),
      Offset(w, 7 * sx),
      Paint()
        ..color = AppColors.gold
        ..strokeWidth = 1.5 * sx,
    );

    // Traînée dorée en diagonale (bas → haut-droite).
    canvas.drawLine(
      Offset(215.5 * sx, h),
      Offset(326 * sx, h - 46.6 * sx),
      Paint()
        ..color = AppColors.gold.withValues(alpha: 0.85)
        ..strokeWidth = 3.5 * sx
        ..strokeCap = StrokeCap.round,
    );

    // « 2027 » incliné + deux grappes de confettis, à droite.
    final yearY = yearYFraction * h;
    _confetti(canvas, Offset(286 * sx, yearY - 20 * sx), sx);
    _confetti(canvas, Offset(284 * sx, yearY + 20 * sx), sx);
    _year(canvas, Offset(288 * sx, yearY), sx);

    // Nœud-cadeau doré sur le bord haut.
    canvas.save();
    canvas.translate(bowXFraction * w, 10 * sx);
    canvas.scale(sx * 0.8);
    _bow(canvas);
    canvas.restore();
  }

  /// Une petite grappe de confettis (traits colorés inclinés + points) centrée
  /// en [c].
  void _confetti(Canvas canvas, Offset c, double s) {
    const specs = <(double, double, double, Color)>[
      (-22, -4, 22, AppColors.gold),
      (-11, 1, 44, KoraFestive.berry),
      (3, -3, 81, AppColors.white),
      (16, 2, 149, AppColors.gold),
    ];
    for (final (dx, dy, ang, color) in specs) {
      canvas.save();
      canvas.translate(c.dx + dx * s, c.dy + dy * s);
      canvas.rotate(ang * math.pi / 180);
      canvas.drawRRect(
        RRect.fromRectAndRadius(
          Rect.fromLTWH(0, 0, 1.8 * s, 3.6 * s),
          Radius.circular(0.8 * s),
        ),
        Paint()..color = color,
      );
      canvas.restore();
    }
    canvas.drawCircle(
      Offset(c.dx - 4 * s, c.dy + 5 * s),
      1.1 * s,
      Paint()..color = KoraFestive.sapin,
    );
    canvas.drawCircle(
      Offset(c.dx + 20 * s, c.dy),
      1.1 * s,
      Paint()..color = KoraFestive.berry,
    );
  }

  void _year(Canvas canvas, Offset c, double s) {
    final tp = TextPainter(
      text: TextSpan(
        text: '2027',
        style: TextStyle(
          color: AppColors.gold,
          fontSize: 15 * s,
          fontWeight: FontWeight.w800,
          height: 1,
        ),
      ),
      textDirection: TextDirection.ltr,
    )..layout();
    canvas.save();
    canvas.translate(c.dx, c.dy);
    canvas.rotate(-7 * math.pi / 180);
    tp.paint(canvas, Offset(-tp.width / 2, -tp.height / 2));
    canvas.restore();
  }

  /// Le nœud-cadeau doré (deux boucles, deux rubans, un cœur), centré en (0,0),
  /// repris trait pour trait de la maquette (échelle appliquée par l'appelant).
  void _bow(Canvas canvas) {
    final gold = Paint()..color = AppColors.gold;
    final stroke = Paint()
      ..color = _bowStroke
      ..style = PaintingStyle.stroke
      ..strokeWidth = 1.2;

    final tails = Path()
      ..moveTo(-2, 2)
      ..relativeLineTo(-11, 19)
      ..relativeLineTo(7, -2)
      ..relativeLineTo(3, 6)
      ..relativeLineTo(5, -20)
      ..close()
      ..moveTo(2, 2)
      ..relativeLineTo(11, 19)
      ..relativeLineTo(-7, -2)
      ..relativeLineTo(-3, 6)
      ..relativeLineTo(-5, -20)
      ..close();
    canvas.drawPath(tails, gold);
    canvas.drawPath(tails, stroke..strokeWidth = 0.8);

    final loops = Path()
      ..moveTo(0, 0)
      ..cubicTo(-14, -19, -33, -12, -27, -2)
      ..cubicTo(-22, 5, -9, 5, 0, 0)
      ..close()
      ..moveTo(0, 0)
      ..cubicTo(14, -19, 33, -12, 27, -2)
      ..cubicTo(22, 5, 9, 5, 0, 0)
      ..close();
    canvas.drawPath(loops, gold);
    canvas.drawPath(loops, stroke..strokeWidth = 1.2);

    canvas.drawCircle(Offset.zero, 5, gold);
    canvas.drawCircle(Offset.zero, 5, stroke);
  }

  @override
  bool shouldRepaint(_GiftCardDecorPainter oldDelegate) =>
      oldDelegate.bowXFraction != bowXFraction ||
      oldDelegate.yearYFraction != yearYFraction;
}

/// Horloge festive « compte à rebours vers 2027 » (concept 3) : un cadran doré
/// gradué, deux aiguilles, l'année au centre et une pastille d'état posée en bas
/// à droite. Sert d'illustration aux écrans « Vérification du paiement »
/// ([year] « 2026 », pastille rafraîchissement, aiguilles qui tournent) et
/// « Voyage confirmé » ([celebrate] à vrai : aiguilles sur minuit, [year]
/// « 2027 », gerbe d'étoiles rayonnante animée, pastille coche).
class KoraFestiveCountdownClock extends StatefulWidget {
  const KoraFestiveCountdownClock({
    super.key,
    required this.year,
    required this.badgeIcon,
    this.celebrate = false,
  });

  /// L'année affichée au centre du cadran (« 2026 » ou « 2027 »).
  final String year;

  /// L'icône de la pastille d'état (rafraîchissement, coche…).
  final IconData badgeIcon;

  /// Célébration : aiguilles figées sur minuit et gerbe d'étoiles animée.
  final bool celebrate;

  @override
  State<KoraFestiveCountdownClock> createState() =>
      _KoraFestiveCountdownClockState();
}

class _KoraFestiveCountdownClockState extends State<KoraFestiveCountdownClock>
    with SingleTickerProviderStateMixin {
  late final AnimationController _controller;

  @override
  void initState() {
    super.initState();
    _controller = AnimationController(
      vsync: this,
      duration: Duration(milliseconds: widget.celebrate ? 2600 : 7000),
    )..repeat();
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final cutout = Theme.of(context).scaffoldBackgroundColor;
    return SizedBox(
      width: 180,
      height: 180,
      child: Stack(
        children: [
          Positioned.fill(
            child: ExcludeSemantics(
              child: RepaintBoundary(
                child: CustomPaint(
                  painter: _CountdownClockPainter(
                    _controller,
                    widget.year,
                    celebrate: widget.celebrate,
                  ),
                ),
              ),
            ),
          ),
          // Pastille d'état, posée sur le bord bas-droit du cadran, SOUS
          // l'année (comme la maquette) et détourée par la couleur de fond
          // (effet « découpe »). Décalée à droite du millésime pour ne pas le
          // masquer.
          Positioned(
            left: 118,
            top: 126,
            child: Container(
              width: 46,
              height: 46,
              alignment: Alignment.center,
              decoration: BoxDecoration(
                color: AppColors.kora,
                borderRadius: BorderRadius.circular(15),
                border: Border.all(color: cutout, width: 3),
              ),
              child: Icon(widget.badgeIcon, size: 22, color: AppColors.white),
            ),
          ),
        ],
      ),
    );
  }
}

class _CountdownClockPainter extends CustomPainter {
  _CountdownClockPainter(this.progress, this.year, {required this.celebrate})
    : super(repaint: progress);

  final Animation<double> progress;
  final String year;
  final bool celebrate;

  @override
  void paint(Canvas canvas, Size size) {
    final c = Offset(size.width / 2, size.height * 0.46);
    final r = size.width * 0.36;
    final t = progress.value;

    // Gerbe d'étoiles rayonnante (célébration).
    if (celebrate) {
      final pulse = 0.5 + 0.5 * math.sin(t * 2 * math.pi);
      final ray = Paint()
        ..strokeWidth = 2.5
        ..strokeCap = StrokeCap.round;
      for (var i = 0; i < 24; i++) {
        final a = i * 2 * math.pi / 24 + t * 0.4;
        final inner = r + 7;
        final outer = r + 14 + 7 * pulse;
        ray.color = (i.isEven ? AppColors.gold : KoraFestive.berry).withValues(
          alpha: 0.65 + 0.35 * pulse,
        );
        canvas.drawLine(
          c + Offset(math.cos(a) * inner, math.sin(a) * inner),
          c + Offset(math.cos(a) * outer, math.sin(a) * outer),
          ray,
        );
      }
    }

    // Cadran : disque blanc, cercle doré, cercle intérieur gris.
    canvas.drawCircle(c, r, Paint()..color = AppColors.white);
    canvas.drawCircle(
      c,
      r,
      Paint()
        ..color = AppColors.gold
        ..style = PaintingStyle.stroke
        ..strokeWidth = 5,
    );
    canvas.drawCircle(
      c,
      r - 9,
      Paint()
        ..color = const Color(0xFFE1E4EA)
        ..style = PaintingStyle.stroke
        ..strokeWidth = 1,
    );

    // Graduations (12), marquées aux heures cardinales.
    for (var i = 0; i < 12; i++) {
      final a = i * math.pi / 6 - math.pi / 2;
      final major = i % 3 == 0;
      final ro = r - 3;
      final ri = r - (major ? 12 : 8);
      canvas.drawLine(
        c + Offset(math.cos(a) * ri, math.sin(a) * ri),
        c + Offset(math.cos(a) * ro, math.sin(a) * ro),
        Paint()
          ..color = AppColors.kora
          ..strokeCap = StrokeCap.round
          ..strokeWidth = major ? 3 : 1.8,
      );
    }

    // Aiguilles : figées sur minuit en célébration, sinon elles tournent.
    final minuteA = celebrate ? -math.pi / 2 : -math.pi / 2 + t * 2 * math.pi;
    final hourA = celebrate
        ? -math.pi / 2
        : -math.pi / 2 + t * 2 * math.pi / 6 - 0.6;
    _hand(canvas, c, hourA, r * 0.78, KoraFestive.berry, 3.5);
    _hand(canvas, c, minuteA, r * 0.56, AppColors.kora, 5);
    canvas.drawCircle(c, 5, Paint()..color = AppColors.gold);

    // Année au centre-bas du cadran.
    final tp = TextPainter(
      text: TextSpan(
        text: year,
        style: TextStyle(
          color: AppColors.kora,
          fontSize: r * 0.29,
          fontWeight: FontWeight.w800,
          height: 1,
        ),
      ),
      textDirection: TextDirection.ltr,
    )..layout();
    tp.paint(canvas, Offset(c.dx - tp.width / 2, c.dy + r * 0.42));
  }

  void _hand(
    Canvas canvas,
    Offset c,
    double a,
    double len,
    Color color,
    double w,
  ) {
    canvas.drawLine(
      c,
      c + Offset(math.cos(a) * len, math.sin(a) * len),
      Paint()
        ..color = color
        ..strokeWidth = w
        ..strokeCap = StrokeCap.round,
    );
  }

  @override
  bool shouldRepaint(_CountdownClockPainter oldDelegate) =>
      oldDelegate.year != year || oldDelegate.celebrate != celebrate;
}

/// Bonnet de Père Noël (concept festif) à poser sur le bouton d'assistance
/// Nœud cadeau doré posé sur le logo des écrans d'ouverture (maquettes
/// Connexion / Email / Nouvel appareil « Cadeaux et feux ») : le logo KORA
/// est « emballé » comme un présent. Dimensions fixes 64×54 ; à placer en
/// débord au-dessus du bord haut du logo dans une `Stack` `Clip.none`.
class KoraFestiveLogoBow extends StatelessWidget {
  const KoraFestiveLogoBow({super.key});

  @override
  Widget build(BuildContext context) {
    return const ExcludeSemantics(
      child: SizedBox(
        width: 64,
        height: 54,
        child: CustomPaint(painter: _LogoBowPainter()),
      ),
    );
  }
}

class _LogoBowPainter extends CustomPainter {
  const _LogoBowPainter();

  static const _gold = Color(0xFFF6B000);
  static const _outline = Color(0xFFC98A00);

  @override
  void paint(Canvas canvas, Size size) {
    // Repère de la maquette : translate(32 22) scale(0.95).
    canvas.save();
    canvas.translate(32, 22);
    canvas.scale(0.95);

    final fill = Paint()..color = _gold;

    // Rubans qui pendent sous le nœud.
    final tails = Path()
      ..moveTo(-2, 2)
      ..relativeLineTo(-11, 19)
      ..relativeLineTo(7, -2)
      ..relativeLineTo(3, 6)
      ..relativeLineTo(5, -20)
      ..close()
      ..moveTo(2, 2)
      ..relativeLineTo(11, 19)
      ..relativeLineTo(-7, -2)
      ..relativeLineTo(-3, 6)
      ..relativeLineTo(-5, -20)
      ..close();
    canvas.drawPath(tails, fill);
    canvas.drawPath(
      tails,
      Paint()
        ..color = _outline
        ..style = PaintingStyle.stroke
        ..strokeWidth = 0.8,
    );

    // Les deux boucles du nœud.
    final loops = Path()
      ..moveTo(0, 0)
      ..cubicTo(-14, -19, -33, -12, -27, -2)
      ..cubicTo(-22, 5, -9, 5, 0, 0)
      ..close()
      ..moveTo(0, 0)
      ..cubicTo(14, -19, 33, -12, 27, -2)
      ..cubicTo(22, 5, 9, 5, 0, 0)
      ..close();
    canvas.drawPath(loops, fill);
    final thick = Paint()
      ..color = _outline
      ..style = PaintingStyle.stroke
      ..strokeWidth = 1.2;
    canvas.drawPath(loops, thick);

    // Plis intérieurs des boucles.
    final creases = Path()
      ..moveTo(-4, -2)
      ..cubicTo(-12, -10, -20, -9, -20, -5)
      ..moveTo(4, -2)
      ..cubicTo(12, -10, 20, -9, 20, -5);
    canvas.drawPath(creases, thick);

    // Nœud central.
    canvas.drawCircle(Offset.zero, 5, fill);
    canvas.drawCircle(Offset.zero, 5, thick);

    canvas.restore();
  }

  @override
  bool shouldRepaint(_LogoBowPainter oldDelegate) => false;
}

/// (FAB « chat »). Dimensions fixes 50×38 ; à placer en débord sur le coin
/// haut-gauche du bouton dans une `Stack` `Clip.none`.
class KoraFestiveSantaHat extends StatelessWidget {
  const KoraFestiveSantaHat({super.key});

  @override
  Widget build(BuildContext context) {
    return const ExcludeSemantics(
      child: SizedBox(
        width: 50,
        height: 38,
        child: CustomPaint(painter: _SantaHatPainter()),
      ),
    );
  }
}

class _SantaHatPainter extends CustomPainter {
  const _SantaHatPainter();

  @override
  void paint(Canvas canvas, Size size) {
    // Corps rouge du bonnet.
    final body = Path()
      ..moveTo(4, 28)
      ..cubicTo(7, 12, 17, 3, 29, 5)
      ..cubicTo(37, 6.5, 42, 13, 43.5, 22)
      ..cubicTo(39.5, 18, 36.5, 17, 34.5, 18)
      ..cubicTo(36, 21, 36.5, 24, 36.5, 28)
      ..close();
    canvas.drawPath(body, Paint()..color = KoraFestive.berry);

    // Repli plus sombre.
    final fold = Path()
      ..moveTo(34.5, 18)
      ..cubicTo(36, 21, 36.5, 24, 36.5, 28)
      ..lineTo(30.5, 28)
      ..cubicTo(31.5, 23, 32.5, 20, 34.5, 18)
      ..close();
    canvas.drawPath(fold, Paint()..color = _ribbonRedDark);

    // Bord blanc.
    final brimStroke = Paint()
      ..style = PaintingStyle.stroke
      ..strokeWidth = 0.7
      ..color = const Color(0xFFDFE3EA);
    final brim = RRect.fromRectAndRadius(
      const Rect.fromLTWH(1, 25, 38, 8),
      const Radius.circular(4),
    );
    canvas.drawRRect(brim, Paint()..color = AppColors.white);
    canvas.drawRRect(brim, brimStroke);

    // Pompon.
    canvas.drawCircle(
      const Offset(43.5, 24),
      4.5,
      Paint()..color = AppColors.white,
    );
    canvas.drawCircle(const Offset(43.5, 24), 4.5, brimStroke);
  }

  @override
  bool shouldRepaint(_SantaHatPainter oldDelegate) => false;
}

/// Décor festif du coin d'une carte billet navy (concept « Guirlande ») : un
/// sapin en haut-droite et des boules suspendues à un fil doré en bas-droite.
/// À superposer DERRIÈRE le contenu de la carte (le texte reste lisible à
/// gauche).
class KoraFestiveTicketCardDecor extends StatelessWidget {
  const KoraFestiveTicketCardDecor({super.key});

  @override
  Widget build(BuildContext context) {
    return const ExcludeSemantics(
      child: RepaintBoundary(
        child: CustomPaint(
          painter: _TicketCardDecorPainter(),
          size: Size.infinite,
        ),
      ),
    );
  }
}

class _TicketCardDecorPainter extends CustomPainter {
  const _TicketCardDecorPainter();

  void _bauble(Canvas canvas, Offset o, Color color) {
    canvas.drawCircle(o, 7, Paint()..color = color.withValues(alpha: 0.25));
    canvas.drawCircle(o, 3.4, Paint()..color = color);
    canvas.drawCircle(
      o,
      3.4,
      Paint()
        ..style = PaintingStyle.stroke
        ..strokeWidth = 0.8
        ..color = AppColors.kora,
    );
  }

  @override
  void paint(Canvas canvas, Size size) {
    // Repère de la maquette : carte 324×198, décor calé en bas-droite.
    final s = size.width / 324;
    canvas.save();
    canvas.translate(0, size.height - 198 * s);
    canvas.scale(s);

    // Fil doré d'où pendent les boules.
    canvas.drawLine(
      const Offset(215.5, 199),
      const Offset(326, 152.4),
      Paint()
        ..color = AppColors.gold.withValues(alpha: 0.85)
        ..strokeWidth = 3.5
        ..strokeCap = StrokeCap.round,
    );
    _bauble(canvas, const Offset(228.5, 192.5), KoraFestive.berry);
    _bauble(canvas, const Offset(250.2, 183.4), AppColors.white);
    _bauble(canvas, const Offset(315.3, 156.1), AppColors.white);

    _drawFirSprig(canvas, const Offset(276, 84), 1);

    canvas.restore();
  }

  @override
  bool shouldRepaint(_TicketCardDecorPainter oldDelegate) => false;
}

/// Décor festif des boutons jaunes (concept « Cadeaux et feux ») : un ruban
/// vertical rouge et son nœud de paquet cadeau sur le côté droit, plus
/// quelques étincelles colorées. À superposer sur le bouton (IgnorePointer),
/// rogné à ses coins. [rightInset] écarte le ruban du bord droit — à augmenter
/// quand le bouton porte une flèche/chevron à droite.
class KoraFestiveButtonDecor extends StatelessWidget {
  const KoraFestiveButtonDecor({super.key, this.rightInset = 34});

  /// Distance du centre du ruban au bord droit du bouton.
  final double rightInset;

  @override
  Widget build(BuildContext context) {
    return ExcludeSemantics(
      child: RepaintBoundary(
        child: CustomPaint(
          painter: _ButtonDecorPainter(rightInset: rightInset),
          size: Size.infinite,
        ),
      ),
    );
  }
}

class _ButtonDecorPainter extends CustomPainter {
  const _ButtonDecorPainter({required this.rightInset});

  final double rightInset;

  @override
  void paint(Canvas canvas, Size size) {
    final w = size.width;
    final h = size.height;
    final ribbonX = w - rightInset;

    // Ruban vertical rouge, deux lisérés dorés, de haut en bas du bouton.
    canvas.drawRect(
      Rect.fromLTWH(ribbonX - 4.5, 0, 9, h),
      Paint()..color = _ribbonRed,
    );
    final goldLine = Paint()
      ..style = PaintingStyle.stroke
      ..strokeWidth = 0.9
      ..color = _ribbonGoldLine;
    canvas.drawLine(Offset(ribbonX - 3, 0), Offset(ribbonX - 3, h), goldLine);
    canvas.drawLine(Offset(ribbonX + 3, 0), Offset(ribbonX + 3, h), goldLine);

    // Quelques étincelles colorées, dispersées à gauche du ruban.
    final spark = Paint()
      ..strokeWidth = 2.6
      ..strokeCap = StrokeCap.round;
    void drawSpark(Offset a, Offset b, Color c) {
      spark.color = c;
      canvas.drawLine(a, b, spark);
    }

    drawSpark(const Offset(16, 12), const Offset(19, 16), _bulbBlue);
    drawSpark(const Offset(30, 38), const Offset(34, 36), _ribbonRed);
    drawSpark(const Offset(12, 36), const Offset(13, 40), _bulbGreenLit);
    drawSpark(const Offset(42, 9), const Offset(46, 10), AppColors.white);

    // Le nœud du paquet cadeau, posé en haut du ruban.
    _drawGiftBow(canvas, Offset(ribbonX, h * 0.4), 0.62);
  }

  void _drawGiftBow(Canvas canvas, Offset center, double scale) {
    canvas.save();
    canvas.translate(center.dx, center.dy);
    canvas.scale(scale);

    final fill = Paint()..color = KoraFestive.berry; // #D8483F
    final stroke = Paint()
      ..style = PaintingStyle.stroke
      ..strokeWidth = 1.2
      ..color = _bowRedDark;

    // Les deux pans qui retombent.
    final tails = Path()
      ..moveTo(-2, 2)
      ..relativeLineTo(-11, 19)
      ..relativeLineTo(7, -2)
      ..relativeLineTo(3, 6)
      ..relativeLineTo(5, -20)
      ..close()
      ..moveTo(2, 2)
      ..relativeLineTo(11, 19)
      ..relativeLineTo(-7, -2)
      ..relativeLineTo(3, 6)
      ..relativeLineTo(-5, -20)
      ..close();
    canvas.drawPath(tails, fill);
    canvas.drawPath(
      tails,
      Paint()
        ..style = PaintingStyle.stroke
        ..strokeWidth = 0.8
        ..color = _bowRedDark,
    );

    // Les deux boucles.
    final loops = Path()
      ..moveTo(0, 0)
      ..cubicTo(-14, -19, -33, -12, -27, -2)
      ..cubicTo(-22, 5, -9, 5, 0, 0)
      ..close()
      ..moveTo(0, 0)
      ..cubicTo(14, -19, 33, -12, 27, -2)
      ..cubicTo(22, 5, 9, 5, 0, 0)
      ..close();
    canvas.drawPath(loops, fill);
    canvas.drawPath(loops, stroke);

    // Le repli intérieur de chaque boucle.
    final inner = Path()
      ..moveTo(-4, -2)
      ..cubicTo(-12, -10, -20, -9, -20, -5)
      ..moveTo(4, -2)
      ..cubicTo(12, -10, 20, -9, 20, -5);
    canvas.drawPath(inner, stroke);

    // Le nœud central.
    canvas.drawCircle(Offset.zero, 5, fill);
    canvas.drawCircle(Offset.zero, 5, stroke);

    canvas.restore();
  }

  @override
  bool shouldRepaint(_ButtonDecorPainter oldDelegate) =>
      oldDelegate.rightInset != rightInset;
}

/// Le vœu de fin d'année (« Joyeux Noël / et bonne année 2027 ») flanqué de
/// deux gerbes d'étincelles qui scintillent, puis trois petits cadeaux posés
/// dessous (concept « Cadeaux et feux », maquette Passagers-3 / Infos-3…).
///
/// S'emploie aussi bien au fil d'une liste (choix des passagers) qu'en pied
/// d'un écran de réglages. Les étincelles restent aux extrémités du vœu, le
/// texte au centre, et les cadeaux sont remontés contre le texte.
class KoraFestiveGiftsGreeting extends StatelessWidget {
  const KoraFestiveGiftsGreeting({super.key});

  @override
  Widget build(BuildContext context) {
    return Column(
      children: [
        Row(
          mainAxisAlignment: MainAxisAlignment.center,
          children: const [
            _GiftSparkle(colors: [AppColors.digital]),
            SizedBox(width: 6),
            Flexible(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Text(
                    'Joyeux Noël',
                    textAlign: TextAlign.center,
                    style: TextStyle(
                      color: AppColors.kora,
                      fontSize: 15.5,
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                  Text(
                    'et bonne année 2027',
                    textAlign: TextAlign.center,
                    style: TextStyle(
                      color: Color(0xFF8A5F00),
                      fontSize: 15.5,
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                ],
              ),
            ),
            SizedBox(width: 6),
            _GiftSparkle(colors: [KoraFestive.berry, AppColors.gold]),
          ],
        ),
        const SizedBox(height: 8),
        const SizedBox(
          height: 54,
          child: Center(
            child: SizedBox(
              width: 214,
              child: CustomPaint(
                size: Size(214, 54),
                painter: _GiftTrioPainter(),
              ),
            ),
          ),
        ),
      ],
    );
  }
}

/// Une petite gerbe d'étincelles qui scintille (12 rais qui respirent),
/// posée de part et d'autre du vœu. Les couleurs se succèdent.
class _GiftSparkle extends StatefulWidget {
  const _GiftSparkle({required this.colors});

  final List<Color> colors;

  @override
  State<_GiftSparkle> createState() => _GiftSparkleState();
}

class _GiftSparkleState extends State<_GiftSparkle>
    with SingleTickerProviderStateMixin {
  late final AnimationController _controller = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 2400),
  )..repeat();

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return IgnorePointer(
      child: SizedBox(
        width: 34,
        height: 34,
        child: CustomPaint(
          painter: _GiftSparklePainter(_controller, widget.colors),
        ),
      ),
    );
  }
}

class _GiftSparklePainter extends CustomPainter {
  _GiftSparklePainter(this.progress, this.colors) : super(repaint: progress);

  final Animation<double> progress;
  final List<Color> colors;

  @override
  void paint(Canvas canvas, Size size) {
    final c = Offset(size.width / 2, size.height / 2);
    final t = progress.value;
    final pulse = 0.75 + 0.25 * math.sin(t * 2 * math.pi);
    final inner = size.width * 0.14;
    final outer = size.width * 0.44 * pulse;
    for (var i = 0; i < 12; i++) {
      final a = i * math.pi / 6;
      final color = colors[i % colors.length];
      final p = Paint()
        ..color = color.withValues(alpha: 0.9)
        ..strokeWidth = 1.1
        ..strokeCap = StrokeCap.round;
      final i0 = Offset(c.dx + math.cos(a) * inner, c.dy + math.sin(a) * inner);
      final o0 = Offset(c.dx + math.cos(a) * outer, c.dy + math.sin(a) * outer);
      canvas.drawLine(i0, o0, p);
      canvas.drawCircle(o0, 1.2, Paint()..color = color);
    }
  }

  @override
  bool shouldRepaint(_GiftSparklePainter oldDelegate) => true;
}

/// Trois cadeaux alignés (navy, rouge, sapin), nœuds dorés/blancs, posés au
/// sol d'un cadre de 54 de haut et centrés dans 214 de large.
class _GiftTrioPainter extends CustomPainter {
  const _GiftTrioPainter();

  void _gift(Canvas canvas, Rect rect, Color box, Color ribbon) {
    canvas.drawRRect(
      RRect.fromRectAndRadius(rect, const Radius.circular(3)),
      Paint()..color = box,
    );
    final rib = Paint()
      ..color = ribbon
      ..strokeWidth = 3.5;
    canvas.drawLine(
      Offset(rect.center.dx, rect.top),
      Offset(rect.center.dx, rect.bottom),
      rib,
    );
    canvas.drawLine(
      Offset(rect.left, rect.center.dy),
      Offset(rect.right, rect.center.dy),
      rib..strokeWidth = 2.5,
    );
  }

  void _bow(Canvas canvas, double cx, double topY, Color color) {
    final paint = Paint()..color = color;
    final left = Path()
      ..moveTo(cx, topY)
      ..lineTo(cx - 8, topY - 6)
      ..lineTo(cx - 8, topY + 1)
      ..close();
    final right = Path()
      ..moveTo(cx, topY)
      ..lineTo(cx + 8, topY - 6)
      ..lineTo(cx + 8, topY + 1)
      ..close();
    canvas.drawPath(left, paint);
    canvas.drawPath(right, paint);
    canvas.drawCircle(Offset(cx, topY), 2.4, paint);
  }

  @override
  void paint(Canvas canvas, Size size) {
    _gift(
      canvas,
      const Rect.fromLTWH(47, 6, 34, 46),
      AppColors.kora,
      AppColors.gold,
    );
    _gift(
      canvas,
      const Rect.fromLTWH(89, 18, 42, 34),
      KoraFestive.berry,
      AppColors.gold,
    );
    _gift(
      canvas,
      const Rect.fromLTWH(139, 10, 30, 42),
      KoraFestive.sapin,
      AppColors.white,
    );
    _bow(canvas, 64, 6, AppColors.gold);
    _bow(canvas, 110, 18, AppColors.gold);
    _bow(canvas, 154, 10, AppColors.white);
  }

  @override
  bool shouldRepaint(_GiftTrioPainter oldDelegate) => false;
}
