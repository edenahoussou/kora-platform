import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../injection/injection.dart';
import 'release_catalog.dart';
import 'store_update.dart';

/// Demande s'il y a une mise à jour **boutique** à installer, et la propose.
///
/// Deux moments : au **lancement**, parce qu'une version peut être sortie
/// pendant que l'app dormait ; et au **retour au premier plan**, parce
/// qu'une app terrain reste ouverte des jours sans être relancée.
///
/// Sur Android (Play), tout vient de Google Play et ce widget n'affiche
/// rien : Play sait déjà le faire. Sur iOS, Apple ne publie aucune API de
/// mise à jour en place : c'est l'app qui compare et qui propose, et
/// « Mettre à jour » ouvre la fiche de la boutique.
///
/// Distinct de `AppUpdateGate` (MEZ-150), qui couvre la distribution
/// **hors store** (APK sideloadé sur P501). Les deux cohabitent : chacun
/// se tait là où l'autre agit.
///
/// Rien de tout cela ne peut empêcher d'utiliser l'application : toute
/// panne du contrôle se termine en silence.
class StoreUpdateGate extends StatefulWidget {
  const StoreUpdateGate({required this.child, super.key});

  final Widget child;

  @override
  State<StoreUpdateGate> createState() => _StoreUpdateGateState();
}

class _StoreUpdateGateState extends State<StoreUpdateGate>
    with WidgetsBindingObserver {
  /// Vrai dès que l'agent a répondu « Plus tard ».
  ///
  /// Gardé **en mémoire seulement** : il disparaît avec le processus, donc
  /// la proposition revient au prochain lancement à froid. Le stocker sur
  /// le disque le ferait taire des jours, et une version corrective ne
  /// serait jamais installée.
  var _postponed = false;

  /// Un contrôle est déjà en vol : deux propositions superposées
  /// vaudraient deux boîtes de dialogue pour une seule mise à jour.
  var _checking = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);

    // Après la première image : la question ne doit pas retarder
    // l'affichage.
    WidgetsBinding.instance.addPostFrameCallback((_) => _check());
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) unawaited(_check());
  }

  Future<void> _check() async {
    if (_checking || _postponed) return;
    _checking = true;

    try {
      final update = getIt<StoreUpdate>();

      // Android d'abord : quand Play prend la main, il occupe l'écran et
      // il n'y a rien à proposer par-dessus.
      await update.run();

      final release = await update.storeUpdate();
      if (release == null || !mounted) return;

      await _propose(release);
    } on Exception {
      // Rien de ce qui touche à la mise à jour ne doit empêcher d'utiliser
      // l'application.
    } finally {
      _checking = false;
    }
  }

  Future<void> _propose(StoreRelease release) async {
    final version = release.version.toString();

    // La modale de KORA, comme partout ailleurs dans l'app. Elle reste
    // **refusable** : bloquer l'écran empêcherait de scanner un billet ou
    // d'ouvrir un manifeste déjà chargé. Un refus vaut pour la session ;
    // la proposition revient au prochain lancement à froid.
    final accepted = await KoraDialogs.confirm(
      context,
      title: 'Mise à jour disponible',
      description:
          'La version $version de KORA OPS Mobile est disponible. '
          'Mettez à jour pour profiter des dernières améliorations.',
      confirmLabel: 'Mettre à jour',
      cancelLabel: 'Plus tard',
      buttonsAxis: Axis.vertical,
    );

    if (!accepted) {
      _postponed = true;
      return;
    }

    if (!mounted) return;

    await _open(release.storeUrl);
  }

  Future<void> _open(String url) async {
    final target = Uri.tryParse(url);
    if (target == null) return;

    try {
      await launchUrl(target, mode: LaunchMode.externalApplication);
    } on Exception {
      // Boutique introuvable sur cet appareil : on ne peut rien faire de
      // plus, et surtout pas retenir l'agent.
      if (mounted) {
        KoraToaster.show(context, "Impossible d'ouvrir la boutique.");
      }
    }
  }

  @override
  Widget build(BuildContext context) => widget.child;
}
