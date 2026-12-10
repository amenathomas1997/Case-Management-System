package org.casemanagement.app.ui

import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Typography
import androidx.compose.ui.unit.sp
import androidx.compose.material3.darkColorScheme
import androidx.compose.material3.lightColorScheme
import androidx.compose.runtime.Composable
import androidx.compose.ui.graphics.Color

// The iPhone app's colours (CMSBrand and the rest): navy on white, light blue on near-black.
// 4.45.0 (WCAG 2.2 AAA, 1.4.6): every text colour here is 7:1 or more against every background it
// is shown on (the page, a dialog, the tab bar, the tinted box behind an error), in both themes;
// V445Test works the ratios out from this file. The container colours are set here, so dialogs and
// the tab bar no longer fall back to Material's purple-grey defaults.
private val Light = lightColorScheme(
    primary = Color(0xFF1E3A8A), onPrimary = Color.White,
    primaryContainer = Color(0xFFDCE4FB), onPrimaryContainer = Color(0xFF0F1F4D),
    secondary = Color(0xFF0F5F5C), onSecondary = Color.White,
    error = Color(0xFF7F1D1D), onError = Color.White,
    background = Color.White, onBackground = Color(0xFF111827),
    surface = Color.White, onSurface = Color(0xFF111827),
    surfaceVariant = Color(0xFFF1F3F8), onSurfaceVariant = Color(0xFF374151),
    outline = Color(0xFF6B7280), outlineVariant = Color(0xFFC9CED8),
    surfaceContainerLowest = Color.White, surfaceContainerLow = Color(0xFFF7F8FB), surfaceContainer = Color(0xFFF1F3F8),
    surfaceContainerHigh = Color(0xFFECEFF5), surfaceContainerHighest = Color(0xFFE5E9F1),
    surfaceTint = Color(0xFF1E3A8A),
)
private val Dark = darkColorScheme(
    primary = Color(0xFFC2D0FB), onPrimary = Color(0xFF0F1F4D),
    primaryContainer = Color(0xFF253A75), onPrimaryContainer = Color(0xFFE3E9FD),
    secondary = Color(0xFF7FD6D1), onSecondary = Color(0xFF00302E),
    error = Color(0xFFFFB4AB), onError = Color(0xFF690005),
    background = Color(0xFF111318), onBackground = Color(0xFFE5E7EB),
    surface = Color(0xFF111318), onSurface = Color(0xFFE5E7EB),
    surfaceVariant = Color(0xFF1F2430), onSurfaceVariant = Color(0xFFD1D5DB),
    outline = Color(0xFF9CA3AF), outlineVariant = Color(0xFF434852),
    surfaceContainerLowest = Color(0xFF0C0E12), surfaceContainerLow = Color(0xFF171A20), surfaceContainer = Color(0xFF1B1E25),
    surfaceContainerHigh = Color(0xFF22252C), surfaceContainerHighest = Color(0xFF25282F),
    surfaceTint = Color(0xFFC2D0FB),
)

// 4.45.0 (1.4.8): the small text styles (a row's second line, an error under a field, a tab's label)
// have a line height of one and a half times their size, as the larger body text already has.
private val CmsType = Typography().let { t ->
    t.copy(
        bodyMedium = t.bodyMedium.copy(lineHeight = 21.sp),
        bodySmall = t.bodySmall.copy(lineHeight = 18.sp),
        labelMedium = t.labelMedium.copy(lineHeight = 18.sp),
    )
}

@Composable
fun CmsTheme(content: @Composable () -> Unit) {
    MaterialTheme(colorScheme = if (isSystemInDarkTheme()) Dark else Light, typography = CmsType, content = content)
}
