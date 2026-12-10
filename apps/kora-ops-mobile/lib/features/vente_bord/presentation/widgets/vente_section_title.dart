import 'package:flutter/material.dart';

import '../../../../app/theme/app_spacing.dart';
import '../../../../app/theme/app_text_styles.dart';
import '../../../../app/theme/kora_colors.dart';

/// Un intertitre de section, avec sa glose.
///
/// Le surtitre seul (« Montée ») laisse le convoyeur deviner ; la glose
/// dit en trois mots ce qu'on attend de lui.
class VenteSectionTitle extends StatelessWidget {
  const VenteSectionTitle({required this.label, this.hint, super.key});

  final String label;
  final String? hint;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return Padding(
      padding: const EdgeInsets.only(bottom: AppSpacing.sm),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.baseline,
        textBaseline: TextBaseline.alphabetic,
        children: <Widget>[
          Text(
            label.toUpperCase(),
            style: AppTextStyles.eyebrow(koraColors.textMuted),
          ),
          if (hint != null) ...<Widget>[
            const SizedBox(width: AppSpacing.sm),
            Expanded(
              child: Text(
                hint!,
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: AppTextStyles.caption(koraColors.textMuted),
              ),
            ),
          ],
        ],
      ),
    );
  }
}
