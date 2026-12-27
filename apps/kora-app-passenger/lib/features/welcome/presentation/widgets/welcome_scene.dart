import 'dart:math' as math;
import 'dart:ui';

import 'package:flutter/material.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../../../core/env/festive_theme.dart';

/// `.welcome-scene` : la scène illustrée en tête de l'écran de bienvenue —
/// dégradé navy, orbites, trait doré, la route parcourue par le bus, et la
/// pastille de réassurance.
///
/// Couleurs fixes : la scène reste navy quel que soit le thème, comme
/// l'en-tête de l'accueil.
class WelcomeScene extends StatefulWidget {
  const WelcomeScene({super.key, this.height = 388});

  final double height;

  @override
  State<WelcomeScene> createState() => _WelcomeSceneState();
}

class _WelcomeSceneState extends State<WelcomeScene>
    with SingleTickerProviderStateMixin {
  /// `animation: busTravel 4.8s infinite` — le bus parcourt la route en
  /// boucle, de la gauche vers la droite (voir [_Route]).
  late final AnimationController _bus = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 4800),
  );

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();

    // Respecte « réduire les animations » du système : le bus se pose
    // alors au départ de la route, sans boucler.
    if (MediaQuery.disableAnimationsOf(context)) {
      _bus.stop();
    } else if (!_bus.isAnimating) {
      _bus.repeat();
    }
  }

  @override
  void dispose() {
    _bus.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final topInset = MediaQuery.paddingOf(context).top;
    final isDark = Theme.of(context).brightness == Brightness.dark;
    final festive = FestiveTheme.isActive;

    return Container(
      clipBehavior: Clip.antiAlias,
      decoration: const BoxDecoration(
        borderRadius: BorderRadius.vertical(bottom: Radius.circular(54)),
      ),
      // Le dégradé finit sur du navy, qui est aussi le fond de page en
      // thème sombre : l'arrondi du bas s'y dissout. Un filet le
      // redessine, en `foregroundDecoration` — une bordure posée dans
      // `decoration` se peindrait sous la scène.
      foregroundDecoration: isDark
          ? BoxDecoration(
              border: Border.all(color: context.koraColors.line),
              borderRadius: const BorderRadius.vertical(
                bottom: Radius.circular(54),
              ),
            )
          : null,
      child: SizedBox(
        height: widget.height,
        child: DecoratedBox(
          // `linear-gradient(155deg, #00153b 0%, var(--kora) 64%, #00306e)`
          decoration: const BoxDecoration(
            gradient: LinearGradient(
              begin: Alignment.topLeft,
              end: Alignment.bottomRight,
              colors: [Color(0xFF00153B), AppColors.kora, Color(0xFF00306E)],
              stops: [0, 0.64, 1],
            ),
          ),
          child: Stack(
            children: [
              // `radial-gradient(circle at 85% 12%, rgba(0,87,184,.54), …)`
              const Positioned.fill(
                child: DecoratedBox(
                  decoration: BoxDecoration(
                    gradient: RadialGradient(
                      center: Alignment(0.7, -0.76),
                      radius: 0.66,
                      colors: [Color(0x8A0057B8), Colors.transparent],
                    ),
                  ),
                ),
              ),
              // Fêtes (MEZ-236) : neige qui tombe et étoiles qui scintillent
              // sur tout le panneau, derrière l'art (orbites, route, bus).
              if (festive)
                const Positioned.fill(child: KoraFestiveHeroBackdrop()),
              // `.welcome-orbit` — deux cercles filaires sortant du cadre.
              const _Orbit(size: 290, right: -82, top: 44),
              const _Orbit(size: 190, right: -32, top: 94),
              // `.welcome-scene::after` — le grand trait doré incliné.
              Positioned(
                right: -135,
                bottom: 50,
                child: Transform.rotate(
                  angle: -24 * math.pi / 180,
                  child: Container(
                    width: 510,
                    height: 7,
                    decoration: BoxDecoration(
                      gradient: const LinearGradient(
                        colors: [Colors.transparent, AppColors.gold],
                        stops: [0, 0.2],
                      ),
                      borderRadius: BorderRadius.circular(AppRadius.pill),
                      boxShadow: [
                        BoxShadow(
                          color: AppColors.white.withValues(alpha: 0.13),
                          offset: const Offset(0, -14),
                        ),
                      ],
                    ),
                  ),
                ),
              ),
              // Fêtes (MEZ-236, concept 3 « Cadeaux et feux ») : feux
              // d'artifice, confettis et l'année dorée sur la scène de
              // bienvenue. La route et ses arrêts restent (comme la maquette
              // Bienvenue-3), seul le bus devient festif (voir [_Route]).
              if (festive) ...[
                const Positioned.fill(
                  child: IgnorePointer(child: KoraFestiveFireworks()),
                ),
                const Positioned(
                  // Posé juste au-dessus de la route, à gauche (maquette
                  // Bienvenue-3) — assez bas pour ne pas chevaucher le logo.
                  left: 28,
                  top: 148,
                  child: Text(
                    '2027',
                    style: TextStyle(
                      color: AppColors.gold,
                      fontSize: 48,
                      height: 1,
                      fontWeight: FontWeight.w800,
                      letterSpacing: -2,
                    ),
                  ),
                ),
              ],
              const _Star(left: 42, top: 145),
              const _Star(right: 48, top: 132),
              const _Star(right: 115, top: 248),
              Positioned(
                left: 37,
                right: 37,
                top: 196,
                height: 57,
                child: _Route(progress: _bus, festive: festive),
              ),
              Positioned(
                left: 20,
                right: 20,
                top: topInset + 13,
                child: const _Brand(),
              ),
              const Positioned(
                left: 0,
                right: 0,
                bottom: 27,
                child: Center(child: _ServicePill()),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// `.welcome-brand` : le logo et la signature de la marque.
class _Brand extends StatelessWidget {
  const _Brand();

  @override
  Widget build(BuildContext context) {
    return Row(
      mainAxisAlignment: MainAxisAlignment.spaceBetween,
      children: [
        Container(
          width: 112,
          height: 58,
          padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 7),
          decoration: BoxDecoration(
            color: AppColors.white,
            borderRadius: BorderRadius.circular(14),
            boxShadow: [
              BoxShadow(
                color: Colors.black.withValues(alpha: 0.18),
                offset: const Offset(0, 12),
                blurRadius: 30,
              ),
            ],
          ),
          child: ClipRRect(
            borderRadius: BorderRadius.circular(AppRadius.sm),
            child: Image.asset(
              'assets/images/kora_logo.png',
              fit: BoxFit.cover,
            ),
          ),
        ),
        Flexible(
          child: Text(
            'VOYAGEZ PLUS LOIN',
            textAlign: TextAlign.right,
            style: TextStyle(
              color: AppColors.white.withValues(alpha: 0.62),
              fontSize: 9,
              fontWeight: FontWeight.w800,
              letterSpacing: 1.17, // .13em × 9
            ),
          ),
        ),
      ],
    );
  }
}

/// `.welcome-orbit` : un cercle filaire décoratif.
class _Orbit extends StatelessWidget {
  const _Orbit({required this.size, required this.right, required this.top});

  final double size;
  final double right;
  final double top;

  @override
  Widget build(BuildContext context) {
    return Positioned(
      right: right,
      top: top,
      child: Container(
        width: size,
        height: size,
        decoration: BoxDecoration(
          shape: BoxShape.circle,
          border: Border.all(color: AppColors.white.withValues(alpha: 0.09)),
        ),
      ),
    );
  }
}

/// `.welcome-stars i` : une étoile dorée, cerclée et auréolée.
class _Star extends StatelessWidget {
  const _Star({this.left, this.right, required this.top});

  final double? left;
  final double? right;
  final double top;

  @override
  Widget build(BuildContext context) {
    return Positioned(
      left: left,
      right: right,
      top: top,
      child: Container(
        width: 5,
        height: 5,
        decoration: BoxDecoration(
          shape: BoxShape.circle,
          border: Border.all(color: AppColors.gold),
          boxShadow: [
            BoxShadow(
              color: AppColors.gold.withValues(alpha: 0.65),
              blurRadius: 12,
            ),
          ],
        ),
      ),
    );
  }
}

/// `.welcome-route` : les deux arrêts, la route, et le bus qui la parcourt.
class _Route extends StatelessWidget {
  const _Route({required this.progress, this.festive = false});

  final Animation<double> progress;

  /// Fêtes : le bus doré « K » cède la place au bus enguirlandé chargé de
  /// cadeaux (maquette Bienvenue-3).
  final bool festive;

  @override
  Widget build(BuildContext context) {
    return Row(
      children: [
        const _Station(),
        Expanded(
          // Hauteur explicite : sans elle, la pile se règle sur la route
          // (2px) et le bus, posé dedans, se retrouve écrasé à la même
          // hauteur.
          child: SizedBox(
            height: 57,
            child: Stack(
              clipBehavior: Clip.none,
              alignment: Alignment.center,
              children: [
                // `.welcome-road` : le ruban qui va du blanc au doré.
                Center(
                  child: Container(
                    height: 2,
                    decoration: const BoxDecoration(
                      gradient: LinearGradient(
                        colors: [
                          Color(0x80FFFFFF),
                          Color(0x26FFFFFF),
                          AppColors.gold,
                        ],
                        stops: [0, 0.68, 1],
                      ),
                    ),
                  ),
                ),
                Positioned.fill(
                  child: AnimatedBuilder(
                    animation: progress,
                    builder: (context, _) => Align(
                      // `busTravel` : le bus parcourt la route de la
                      // gauche vers la droite, en boucle.
                      alignment: Alignment(progress.value * 2 - 1, 0),
                      child: Transform.translate(
                        // `.welcome-bus { top: -15px }` : il roule SUR la
                        // ligne — sa caisse au-dessus, ses roues posées
                        // dessus. Le bus festif, plus haut (cadeaux sur le
                        // toit), est remonté un peu plus.
                        offset: Offset(0, festive ? -24 : -15),
                        child: festive ? const _FestiveBus() : const _Bus(),
                      ),
                    ),
                  ),
                ),
              ],
            ),
          ),
        ),
        const _Station(isFinish: true),
      ],
    );
  }
}

/// `.welcome-station` : un arrêt, cerclé de blanc au départ et de doré à
/// l'arrivée.
class _Station extends StatelessWidget {
  const _Station({this.isFinish = false});

  final bool isFinish;

  @override
  Widget build(BuildContext context) {
    final ring = isFinish ? AppColors.gold : AppColors.white;

    return Container(
      width: 14,
      height: 14,
      decoration: BoxDecoration(
        shape: BoxShape.circle,
        color: AppColors.kora,
        border: Border.all(color: ring, width: 3),
        boxShadow: [
          BoxShadow(
            color: ring.withValues(alpha: isFinish ? 0.11 : 0.08),
            spreadRadius: 5,
          ),
        ],
      ),
    );
  }
}

/// `.welcome-bus` : la pastille dorée qui parcourt la route, roues
/// comprises.
class _Bus extends StatelessWidget {
  const _Bus();

  @override
  Widget build(BuildContext context) {
    return SizedBox(
      width: 30,
      height: 34,
      child: Stack(
        clipBehavior: Clip.none,
        alignment: Alignment.topCenter,
        children: [
          Container(
            width: 30,
            height: 28,
            alignment: Alignment.center,
            decoration: BoxDecoration(
              color: AppColors.gold,
              borderRadius: const BorderRadius.only(
                topLeft: Radius.circular(8),
                topRight: Radius.circular(9),
                bottomLeft: Radius.circular(5),
                bottomRight: Radius.circular(5),
              ),
              boxShadow: [
                BoxShadow(
                  color: AppColors.gold.withValues(alpha: 0.3),
                  offset: const Offset(0, 8),
                  blurRadius: 20,
                ),
              ],
            ),
            child: const Text(
              'K',
              style: TextStyle(
                color: AppColors.kora,
                fontSize: 12,
                fontWeight: FontWeight.w900,
                fontStyle: FontStyle.italic,
              ),
            ),
          ),
          const Positioned(bottom: 3, left: 4, child: _Wheel()),
          const Positioned(bottom: 3, right: 4, child: _Wheel()),
        ],
      ),
    );
  }
}

/// Fêtes (MEZ-236, concept 3) : le bus enguirlandé chargé de cadeaux de la
/// maquette Bienvenue-3 — carrosserie blanche, cabine bleutée, fenêtres
/// dorées, roues, trois cadeaux sur le toit et une guirlande dorée. Il
/// remplace le bus doré « K » sur la route festive.
class _FestiveBus extends StatelessWidget {
  const _FestiveBus();

  @override
  Widget build(BuildContext context) {
    return const SizedBox(
      width: 78,
      height: 64,
      child: CustomPaint(painter: _FestiveBusPainter()),
    );
  }
}

class _FestiveBusPainter extends CustomPainter {
  const _FestiveBusPainter();

  @override
  void paint(Canvas canvas, Size size) {
    const busW = 70.0;
    const busH = 30.0;
    const left = 4.0;
    const top = 22.0;
    final cx = size.width / 2;
    final baseY = top + busH; // ligne du sol (roues)
    const radius = Radius.circular(7);

    // Carrosserie blanche.
    canvas.drawRRect(
      RRect.fromRectAndRadius(
        const Rect.fromLTWH(left, top, busW, busH),
        radius,
      ),
      Paint()..color = AppColors.white,
    );
    // Cabine avant bleutée.
    canvas.drawRRect(
      RRect.fromRectAndCorners(
        Rect.fromLTWH(left + busW * 0.72, top, busW * 0.28, busH),
        topRight: radius,
        bottomRight: radius,
      ),
      Paint()..color = const Color(0xFFBFE0FF),
    );
    // Fenêtres dorées.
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
          const Radius.circular(2),
        ),
        win,
      );
    }
    // Roues.
    final wheel = Paint()..color = const Color(0xFF0B1B33);
    const wr = busH * 0.2;
    canvas.drawCircle(Offset(left + busW * 0.26, baseY), wr, wheel);
    canvas.drawCircle(Offset(left + busW * 0.74, baseY), wr, wheel);
    // Cadeaux sur le toit (rouge, doré, vert).
    const gifts = [KoraFestive.berry, AppColors.gold, KoraFestive.sapin];
    const giftW = busW * 0.14;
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
    // Guirlande dorée le long du toit, festonnée d'ampoules.
    const gy = top + busH * 0.12;
    final garland = Path()..moveTo(left + 2, gy);
    garland.quadraticBezierTo(cx, top + busH * 0.3, left + busW - 2, gy);
    canvas.drawPath(
      garland,
      Paint()
        ..color = AppColors.gold
        ..strokeWidth = 2
        ..style = PaintingStyle.stroke
        ..strokeCap = StrokeCap.round,
    );
    // Quelques ampoules rouge/vert/blanc sur la guirlande.
    const bulbs = [KoraFestive.berry, KoraFestive.sapin, AppColors.white];
    for (var i = 0; i < 5; i++) {
      final t = (i + 1) / 6;
      // Hauteur suivant la courbe quadratique de la guirlande.
      final by =
          (1 - t) * (1 - t) * gy +
          2 * (1 - t) * t * (top + busH * 0.3) +
          t * t * gy;
      canvas.drawCircle(
        Offset(left + 2 + (busW - 4) * t, by + 1.5),
        1.4,
        Paint()..color = bulbs[i % 3],
      );
    }
  }

  @override
  bool shouldRepaint(_FestiveBusPainter oldDelegate) => false;
}

class _Wheel extends StatelessWidget {
  const _Wheel();

  @override
  Widget build(BuildContext context) {
    return Container(
      width: 5,
      height: 5,
      decoration: BoxDecoration(
        shape: BoxShape.circle,
        color: AppColors.white,
        border: Border.all(color: AppColors.kora, width: 2),
      ),
    );
  }
}

/// `.welcome-service-pill` : la réassurance posée en bas de la scène.
class _ServicePill extends StatelessWidget {
  const _ServicePill();

  @override
  Widget build(BuildContext context) {
    return DecoratedBox(
      decoration: BoxDecoration(
        borderRadius: BorderRadius.circular(17),
        boxShadow: [
          BoxShadow(
            color: Colors.black.withValues(alpha: 0.13),
            offset: const Offset(0, 14),
            blurRadius: 35,
          ),
        ],
      ),
      // `backdrop-filter: blur(12px)` : la pastille est en verre dépoli,
      // elle floute la scène derrière elle. Un simple blanc translucide ne
      // rendait que la transparence, pas le flou.
      child: ClipRRect(
        borderRadius: BorderRadius.circular(17),
        child: BackdropFilter(
          filter: ImageFilter.blur(sigmaX: 12, sigmaY: 12),
          child: Container(
            width: 244,
            constraints: const BoxConstraints(minHeight: 57),
            padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 9),
            decoration: BoxDecoration(
              color: AppColors.white.withValues(alpha: 0.09),
              borderRadius: BorderRadius.circular(17),
              border: Border.all(
                // `rgba(255,255,255,.13)` suffit sur le dégradé clair du
                // haut ; posé plus bas, sur le navy du thème sombre, ce
                // filet ne se voit plus. On l'appuie juste ce qu'il faut.
                color: AppColors.white.withValues(
                  alpha: Theme.of(context).brightness == Brightness.dark
                      ? 0.28
                      : 0.13,
                ),
              ),
            ),
            child: Row(
              children: [
                Container(
                  width: 34,
                  height: 34,
                  alignment: Alignment.center,
                  decoration: BoxDecoration(
                    color: AppColors.gold,
                    borderRadius: BorderRadius.circular(AppRadius.sm),
                  ),
                  child: const Icon(
                    Icons.verified_user_outlined,
                    size: 18,
                    color: AppColors.kora,
                  ),
                ),
                const SizedBox(width: 9),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      const Text(
                        'Voyage sous contrôle',
                        style: TextStyle(
                          color: AppColors.white,
                          fontSize: 11,
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                      const SizedBox(height: 3),
                      Text(
                        'Billet, paiement et suivi réunis',
                        style: TextStyle(
                          color: AppColors.white.withValues(alpha: 0.52),
                          fontSize: 9,
                        ),
                      ),
                    ],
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
