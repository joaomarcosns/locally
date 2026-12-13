import type { TranslateFn } from '@/hooks/use-translations';

/**
 * Describes the password policy from the passwordrules string the server sends
 * (Password::defaults()->toPasswordRulesString()), so the hint matches what validation enforces.
 */
export function passwordHint(t: TranslateFn, rules: string): string {
    const count = /minlength:\s*(\d+)/.exec(rules)?.[1] ?? '8';

    return rules.includes('required: special')
        ? t(
              'At least :count characters, with upper and lowercase letters, a number, and a symbol.',
              { count },
          )
        : t('At least :count characters.', { count });
}
