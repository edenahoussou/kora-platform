import 'package:flutter/widgets.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../../app/config/app_config.dart';
import '../domain/entities/ops_profile.dart';
import 'cubit/auth_cubit.dart';

/// Profil métier de la session [state], profil de recette compris
/// (`AppConfig.demoProfile`).
OpsProfile opsProfileFor(AuthState state) => OpsProfile.of(
  state is AuthAuthenticated ? state.user : null,
  demo: AppConfig.instance.demoProfile,
);

/// Profil métier de la personne connectée ; l'écran se reconstruit quand
/// la session change.
OpsProfile watchOpsProfile(BuildContext context) =>
    opsProfileFor(context.watch<AuthCubit>().state);
