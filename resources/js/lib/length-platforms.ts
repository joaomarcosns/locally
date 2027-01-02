import type { LengthPlatform } from '@/types';

/** Platforms a key can carry its own length limit for, in the order the server uses (TranslationKey::PLATFORMS). */
export const LENGTH_PLATFORMS: LengthPlatform[] = ['ios', 'android', 'web'];

/** Platform names as shown in the editor (product names, not translated). */
export const LENGTH_PLATFORM_NAMES: Record<LengthPlatform, string> = {
    ios: 'iOS',
    android: 'Android',
    web: 'Web',
};
