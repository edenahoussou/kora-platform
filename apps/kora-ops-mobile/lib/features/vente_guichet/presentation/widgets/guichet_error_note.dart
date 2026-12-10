import 'package:flutter/material.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

/// Encart d'erreur sobre, réutilisé par les étapes du guichet.
class GuichetErrorNote extends StatelessWidget {
  const GuichetErrorNote({required this.message, super.key});

  final String message;

  static const Color _danger = Color(0xFFB00020);

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(bottom: AppSpacing.md),
      child: Container(
        padding: const EdgeInsets.all(AppSpacing.md),
        decoration: BoxDecoration(
          color: _danger.withValues(alpha: 0.08),
          borderRadius: BorderRadius.circular(AppRadius.base),
          border: Border.all(color: _danger.withValues(alpha: 0.3)),
        ),
        child: Row(
          children: <Widget>[
            const Icon(Icons.error_outline_rounded, size: 18, color: _danger),
            const SizedBox(width: AppSpacing.sm),
            Expanded(
              child: Text(
                message,
                style: const TextStyle(color: _danger, fontSize: 12),
              ),
            ),
          ],
        ),
      ),
    );
  }
}
