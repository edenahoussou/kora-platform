import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:go_router/go_router.dart';

import '../../../../app/config/app_config.dart';
import '../../../../app/router/app_routes.dart';
import '../../../../app/theme/app_spacing.dart';
import '../../../../app/theme/app_text_styles.dart';
import '../../../../app/theme/kora_colors.dart';
import '../../../auth/domain/entities/ops_profile.dart';
import '../../../caisse/presentation/widgets/caisse_status_tile.dart';
import '../../../terminal/presentation/cubit/terminal_cubit.dart';
import '../../../vente_guichet/presentation/widgets/guichet_composer_card.dart';
import 'home_navy_header.dart';
import 'home_quick_tile.dart';

/// Accueil d'un agent ou d'un chef d'agence, au comptoir.
///
/// Pas de départ à gérer ni d'embarquement : l'agence vend des billets et
/// tient sa caisse. Dans l'ordre : la recherche de départs (vendre), l'état
/// de la caisse, puis les accès rapides du comptoir (ventes, caisse —
/// aussi onglets de la barre du bas —, alertes, profil).
/// Pas de suivi de position : un guichet ne roule pas.
class AccueilAgenceView extends StatelessWidget {
  const AccueilAgenceView({
    super.key,
    required this.prenom,
    required this.profile,
  });

  final String prenom;
  final OpsProfile profile;

  /// Chevauchement de la carte de recherche sur l'en-tête, comme sur
  /// l'accueil passager.
  static const double _overlap = 34;

  /// Hauteur du bouton d'aide flottant, posé au-dessus de la barre du bas.
  static const double _bottomClearance = 120;

  @override
  Widget build(BuildContext context) {
    final bool caisse = AppConfig.instance.guichetCaisse;
    final TerminalState terminal = context.watch<TerminalCubit>().state;
    final String? agency = terminal is TerminalLinked
        ? terminal.terminal.agencyName
        : null;

    return Scaffold(
      backgroundColor: context.koraColors.background,
      body: AnnotatedRegion<SystemUiOverlayStyle>(
        sized: false,
        value: const SystemUiOverlayStyle(
          statusBarColor: Colors.transparent,
          statusBarIconBrightness: Brightness.light,
          statusBarBrightness: Brightness.dark,
        ),
        child: SingleChildScrollView(
          physics: const AlwaysScrollableScrollPhysics(),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: <Widget>[
              HomeNavyHeader(
                prenom: prenom,
                headline: 'Votre guichet\nest prêt.',
                badge: agency == null || agency.isEmpty
                    ? profile.label
                    : '${profile.label} · $agency',
                bottomSpace: 80,
              ),
              Transform.translate(
                offset: const Offset(0, -_overlap),
                child: Padding(
                  padding: const EdgeInsets.symmetric(horizontal: 18),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: <Widget>[
                      const GuichetComposerCard(),
                      if (caisse) ...<Widget>[
                        const SizedBox(height: AppSpacing.sm),
                        const CaisseStatusTile(),
                      ],
                      const SizedBox(height: AppSpacing.lg),
                      Text(
                        'Accès rapides',
                        style: AppTextStyles.heading2(
                          context.koraColors.textPrimary,
                        ),
                      ),
                      const SizedBox(height: AppSpacing.sm),
                      Row(
                        children: <Widget>[
                          Expanded(
                            child: HomeQuickTile(
                              icon: Icons.receipt_long_rounded,
                              label: 'Ventes',
                              highlighted: true,
                              onTap: () => context.go(AppRoutes.ventesTab),
                            ),
                          ),
                          if (caisse) ...<Widget>[
                            const SizedBox(width: AppSpacing.sm),
                            Expanded(
                              child: HomeQuickTile(
                                icon: Icons.point_of_sale_rounded,
                                label: 'Caisse',
                                onTap: () => context.go(AppRoutes.caisseTab),
                              ),
                            ),
                          ],
                          const SizedBox(width: AppSpacing.sm),
                          Expanded(
                            child: HomeQuickTile(
                              icon: Icons.notifications_rounded,
                              label: 'Alertes',
                              onTap: () =>
                                  context.push(AppRoutes.notifications),
                            ),
                          ),
                          const SizedBox(width: AppSpacing.sm),
                          Expanded(
                            child: HomeQuickTile(
                              icon: Icons.person_rounded,
                              label: 'Profil',
                              onTap: () => context.go(AppRoutes.profil),
                            ),
                          ),
                        ],
                      ),
                    ],
                  ),
                ),
              ),
              // La barre du bas flotte sur la page et le bouton d'aide se
              // pose juste au-dessus : assez de place pour que les accès
              // rapides remontent au-dessus des deux.
              SizedBox(
                height:
                    MediaQuery.of(context).padding.bottom + _bottomClearance,
              ),
            ],
          ),
        ),
      ),
    );
  }
}
