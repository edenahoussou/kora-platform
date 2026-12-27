import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:go_router/go_router.dart';

/// En-tête festif « En route vers 2027 » (MEZ-236, concept 2) des écrans du
/// parcours Réservation qui le réclament : choix de ville, liste des départs
/// et détail du départ. Il remplace [ScreenHeader] en période de fêtes — une
/// bande navy **plein cadre** (bord à bord, qui descend sous la barre de
/// statut comme le hero de l'accueil) portant la scène de nuit
/// ([KoraFestiveTravelScene] : ciel étoilé, feux d'artifice, skyline, panneau
/// « 2027 ») et, par-dessus, le bouton retour, le surtitre et le titre blancs.
///
/// Comme il est plein cadre, l'appelant le place **hors `SafeArea` et hors
/// padding horizontal**, tout en haut du corps de l'écran ; le composant gère
/// lui-même l'encoche (barre de statut) via `MediaQuery.padding.top`.
///
/// Hors période, l'appelant garde son [ScreenHeader] : ce composant n'est
/// instancié que lorsque `FestiveTheme.isActive`.
class FestiveTravelHeader extends StatelessWidget {
  const FestiveTravelHeader({
    super.key,
    required this.eyebrow,
    required this.title,
    this.action,
    this.onBack,
    this.showBack = true,
  });

  final String eyebrow;
  final String title;

  /// Action à droite (p. ex. le bouton « Filtrer » de la liste des départs).
  final Widget? action;

  final VoidCallback? onBack;
  final bool showBack;

  /// Le retour par défaut, repris de [ScreenHeader] : l'écran précédent s'il
  /// y en a un, l'accueil sinon.
  static void _back(BuildContext context) {
    if (context.canPop()) {
      context.pop();
      return;
    }
    context.go('/home');
  }

  @override
  Widget build(BuildContext context) {
    // Plein cadre : la bande navy remonte SOUS la barre de statut (comme le
    // hero de l'accueil). Les icônes système passent donc en clair, et le
    // contenu (retour/titre) est décalé de la hauteur de l'encoche.
    final topInset = MediaQuery.of(context).padding.top;

    return AnnotatedRegion<SystemUiOverlayStyle>(
      sized: false,
      value: const SystemUiOverlayStyle(
        statusBarColor: Colors.transparent,
        statusBarIconBrightness: Brightness.light,
        statusBarBrightness: Brightness.dark,
      ),
      child: DecoratedBox(
        decoration: const BoxDecoration(gradient: KoraFestive.heroGradient),
        child: SizedBox(
          height: topInset + 134,
          child: Stack(
            children: [
              // La scène couvre toute la bande, encoche comprise. `compact` :
              // la rangée de décor (petit bus festif chargé de cadeaux à
              // gauche, sapins, skyline, panneau « 2027 ») se pose sur la
              // ligne de sol, en **bas** de la bande, sans jamais recouvrir le
              // titre — qui est, lui, en haut (maquette « D'où partez-vous ? »,
              // concept 2).
              const Positioned.fill(
                child: KoraFestiveTravelScene(compact: true),
              ),
              // Contenu sous l'encoche. Retour + surtitre + titre, tout en
              // haut (comme la maquette), au-dessus de la scène.
              Positioned(
                top: topInset,
                left: 0,
                right: 0,
                bottom: 0,
                child: Stack(
                  children: [
                    if (showBack)
                      Positioned(
                        top: 8,
                        left: 14,
                        child: _RoundButton(
                          icon: Icons.chevron_left_rounded,
                          onTap: onBack ?? () => _back(context),
                        ),
                      ),
                    if (action != null)
                      Positioned(top: 8, right: 14, child: action!),
                    Positioned(
                      top: 6,
                      left: 64,
                      right: 18,
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Text(
                            eyebrow.toUpperCase(),
                            style: const TextStyle(
                              color: Color(0xFFC5D0E4),
                              fontSize: 10,
                              height: 1.35,
                              fontWeight: FontWeight.w700,
                              letterSpacing: 1,
                            ),
                          ),
                          const SizedBox(height: 3),
                          Text(
                            title,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: const TextStyle(
                              color: AppColors.white,
                              fontSize: 22,
                              height: 1.1,
                              fontWeight: FontWeight.w800,
                              letterSpacing: -0.7,
                            ),
                          ),
                        ],
                      ),
                    ),
                  ],
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// Le bouton rond blanc de l'en-tête festif (retour), repris de la maquette.
class _RoundButton extends StatelessWidget {
  const _RoundButton({required this.icon, required this.onTap});

  final IconData icon;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    return Material(
      color: AppColors.white,
      shape: const CircleBorder(),
      child: InkWell(
        onTap: onTap,
        customBorder: const CircleBorder(),
        child: SizedBox(
          width: 40,
          height: 40,
          child: Icon(icon, size: 24, color: AppColors.kora),
        ),
      ),
    );
  }
}
