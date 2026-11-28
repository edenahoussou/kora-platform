import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:url_launcher/url_launcher.dart';

import '../di/injector.dart';
import '../l10n/app_localization.dart';
import 'app_update.dart';
import 'release_catalog.dart';
import 'update_prompts.dart';

/// Demande s'il y a une mise à jour à installer, et la propose.
///
/// Trois moments, et c'est voulu : au **lancement**, parce qu'une version
/// peut être sortie pendant que l'app dormait ; au **retour au premier
/// plan**, parce qu'une app mobile reste ouverte des semaines sans être
/// relancée ; et au **clic sur la notification** qui annonce la version,
/// parce que ce geste dit qu'on veut la voir.
///
/// Sur Android, tout vient de Google Play et ce widget n'affiche rien :
/// Play sait déjà le faire, dans la langue du téléphone. Sur iOS, Apple
/// ne publie aucune API de mise à jour en place : c'est l'app qui compare
/// et qui propose, et « Mettre à jour » ouvre la fiche de la boutique.
///
/// Rien de tout cela ne peut empêcher d'utiliser l'application : toute
/// panne du contrôle se termine en silence.
class UpdateGate extends StatefulWidget {
  const UpdateGate({required this.child, super.key});

  final Widget child;

  @override
  State<UpdateGate> createState() => _UpdateGateState();
}

class _UpdateGateState extends State<UpdateGate> with WidgetsBindingObserver {
  /// Vrai dès que le voyageur a répondu « Plus tard ».
  ///
  /// Gardé **en mémoire seulement** : il disparaît avec le processus,
  /// donc la proposition revient au prochain lancement à froid. Le
  /// stocker sur le disque le ferait taire des semaines, et une version
  /// corrective ne serait jamais installée.
  var _postponed = false;

  /// Un contrôle est déjà en vol : deux propositions superposées
  /// vaudraient deux boîtes de dialogue pour une seule mise à jour.
  var _checking = false;

  StreamSubscription<void>? _prompts;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);

    // Le clic sur la notification passe outre « Plus tard » : c'est un
    // geste volontaire, qui dit l'inverse de « pas tout de suite ».
    _prompts = getIt<UpdatePrompts>().requests.listen(
      (_) => unawaited(_check(force: true)),
    );

    // Après la première image : la question ne doit pas retarder
    // l'affichage.
    WidgetsBinding.instance.addPostFrameCallback((_) => _check());
  }

  @override
  void dispose() {
    unawaited(_prompts?.cancel());
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) unawaited(_check());
  }

  Future<void> _check({bool force = false}) async {
    if (_checking || (_postponed && !force)) return;
    _checking = true;

    try {
      final update = getIt<AppUpdate>();

      // Android d'abord : quand Play prend la main, il occupe l'écran et
      // il n'y a rien à proposer par-dessus.
      await update.run();

      final release = await update.storeUpdate();
      if (release == null || !mounted) return;

      await _propose(release);
    } on Exception {
      // Rien de ce qui touche à la mise à jour ne doit empêcher
      // d'utiliser l'application.
    } finally {
      _checking = false;
    }
  }

  Future<void> _propose(StoreRelease release) async {
    final l10n = context.l10n;

    final version = release.version.toString();

    final accepted = await showDialog<bool>(
      context: context,
      // Refusable par défaut : la version du jour n'est pas forcément
      // urgente, et bloquer l'écran empêcherait d'ouvrir un billet déjà
      // payé. Une version que **le serveur impose**, elle, ne se referme
      // pas d'un geste — c'est le seul cas où KORA sait que continuer
      // ferait plus de mal que d'attendre.
      barrierDismissible: !release.mandatory,
      builder: (dialog) => PopScope(
        canPop: !release.mandatory,
        child: AlertDialog(
          title: Text(l10n.updateAvailableTitle),
          content: Text(
            release.mandatory
                ? l10n.updateRequiredText(version)
                : l10n.updateAvailableText(version),
          ),
          actions: [
            if (!release.mandatory)
              TextButton(
                onPressed: () => Navigator.of(dialog).pop(false),
                child: Text(l10n.updateLater),
              ),
            TextButton(
              onPressed: () => Navigator.of(dialog).pop(true),
              child: Text(l10n.updateAction),
            ),
          ],
        ),
      ),
    );

    if (accepted != true) {
      // Un refus ne se retient que pour une version proposée. Une
      // version imposée revient au contrôle suivant : la taire
      // reviendrait à contourner la décision du serveur.
      if (!release.mandatory) _postponed = true;
      return;
    }

    await _open(release.storeUrl);
  }

  Future<void> _open(String url) async {
    final target = Uri.tryParse(url);
    if (target == null) return;

    try {
      await launchUrl(target, mode: LaunchMode.externalApplication);
    } on Exception {
      // Boutique introuvable sur cet appareil : on ne peut rien faire de
      // plus, et surtout pas retenir le voyageur.
      if (mounted) KoraToaster.show(context, context.l10n.updateStoreFailed);
    }
  }

  @override
  Widget build(BuildContext context) => widget.child;
}
