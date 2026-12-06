import 'package:flutter/material.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../../../core/utils/title_color.dart';
import '../../domain/entities/payment_catalog.dart';

/// `<button class="card clickable">` : un moyen de paiement, son
/// sous-titre et le chevron d'entrée.
///
/// Partagée entre le parcours billet et le parcours Colis : les deux
/// règlent la même chose, chez les mêmes encaisseurs, et deux
/// présentations pour un seul geste feraient croire à deux paiements.
class PaymentMethodTile extends StatelessWidget {
  const PaymentMethodTile({
    required this.code,
    required this.title,
    required this.lead,
    required this.onTap,
    this.logoAsset,
    this.logoFillsTile = false,
    super.key,
  });

  /// Le code du moyen, qui décide du pictogramme.
  final String code;
  final String title;
  final String lead;

  /// Vrai quand le logo apporte son propre fond et doit remplir la
  /// pastille, au lieu d'être posé sur du blanc.
  final bool logoFillsTile;

  /// Le logo de la passerelle, à la place du pictogramme doré.
  ///
  /// Deux cartes Mobile Money se suivent : c'est la marque de la
  /// passerelle qui les distingue au premier coup d'œil, pas leur
  /// libellé.
  final String? logoAsset;

  /// `null` pour un moyen que le serveur annonce mais n'encaisse pas :
  /// la carte devient inerte et perd son chevron, au lieu d'ouvrir un
  /// écran qui échouerait à la fin.
  final VoidCallback? onTap;

  /// Le logo d'une passerelle, quand il est au dépôt.
  static String? logoOf(String providerCode) => switch (providerCode) {
    'kkiapay' => 'assets/images/kkiapay.png',
    'fedapay' => 'assets/images/fedapay.jpg',
    // Le logo MoMo fourni par MTN, détouré de son fond d'origine :
    // c'est celui que l'avenant de co-marquage impose.
    'mtn_momo' => 'assets/images/momo_mark.png',
    _ => null,
  };

  /// Les marques dont l'image porte déjà son fond et remplit la
  /// pastille.
  static bool fillsTile(String providerCode) => providerCode == 'mtn_momo';

  /// Le pictogramme du moyen : un téléphone pour le Mobile Money, un
  /// portefeuille pour le Wallet, une carte pour le reste.
  IconData get _icon => switch (code) {
    PaymentCatalog.mobileMoneyCode => Icons.smartphone_rounded,
    PaymentCatalog.walletCode => Icons.account_balance_wallet_rounded,
    _ => Icons.credit_card_rounded,
  };

  @override
  Widget build(BuildContext context) {
    final koraColors = context.koraColors;

    return KoraCard(
      onTap: onTap,
      child: Row(
        children: [
          if (logoAsset case final asset?)
            // Le logo MoMo porte son propre fond, imposé par l'avenant :
            // il remplit la pastille, sans blanc ni liseré autour. Les
            // autres marques, elles, sont dessinées pour reposer sur du
            // blanc et le perdraient sur le gris de la carte.
            if (logoFillsTile)
              ClipRRect(
                borderRadius: BorderRadius.circular(AppRadius.input),
                child: Image.asset(
                  asset,
                  width: 52,
                  height: 52,
                  fit: BoxFit.cover,
                ),
              )
            else
              Container(
                width: 52,
                height: 52,
                alignment: Alignment.center,
                decoration: BoxDecoration(
                  color: AppColors.white,
                  borderRadius: BorderRadius.circular(AppRadius.input),
                  border: Border.all(color: koraColors.line),
                ),
                clipBehavior: Clip.antiAlias,
                child: Padding(
                  padding: const EdgeInsets.all(4),
                  child: Image.asset(asset, fit: BoxFit.contain),
                ),
              )
          else
            Container(
              width: 52,
              height: 52,
              alignment: Alignment.center,
              decoration: BoxDecoration(
                color: AppColors.gold,
                borderRadius: BorderRadius.circular(AppRadius.input),
              ),
              child: Icon(_icon, size: 26, color: AppColors.kora),
            ),
          const SizedBox(width: AppSpacing.md),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              mainAxisSize: MainAxisSize.min,
              children: [
                Text(
                  title,
                  style: AppTextStyles.titleMedium(
                    onTap == null
                        ? koraColors.textMuted
                        : context.koraTitleColor,
                  ),
                ),
                const SizedBox(height: 2),
                Text(lead, style: AppTextStyles.body(koraColors.textMuted)),
              ],
            ),
          ),
          if (onTap != null)
            Icon(Icons.chevron_right_rounded, color: koraColors.textMuted),
        ],
      ),
    );
  }
}
