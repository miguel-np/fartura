<?php

declare(strict_types=1);

namespace App\Tests\Unit\Translation;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class TranslationCatalogIntegrityTest extends TestCase
{
    private const LOCALES = ['es', 'gl'];

    public function testLocaleCatalogsHaveIdenticalKeysAndPlaceholders(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (['messages', 'moderation', 'security'] as $domain) {
            $spanish = $this->flatten($this->loadCatalog($root, $domain, 'es'));
            $galician = $this->flatten($this->loadCatalog($root, $domain, 'gl'));

            $spanishKeys = array_keys($spanish);
            $galicianKeys = array_keys($galician);
            sort($spanishKeys, SORT_STRING);
            sort($galicianKeys, SORT_STRING);

            self::assertSame($spanishKeys, $galicianKeys, sprintf('Translation keys differ for domain "%s".', $domain));

            foreach ($spanishKeys as $key) {
                self::assertSame(
                    $this->placeholders((string) $spanish[$key]),
                    $this->placeholders((string) $galician[$key]),
                    sprintf('Placeholder mismatch in %s.%s.', $domain, $key),
                );
            }
        }
    }

    public function testLiteralTwigTranslationReferencesExistInEveryLocale(): void
    {
        $root = dirname(__DIR__, 3);
        $catalogs = [];
        foreach (['messages', 'moderation', 'security'] as $domain) {
            foreach (self::LOCALES as $locale) {
                $catalogs[$domain][$locale] = $this->flatten($this->loadCatalog($root, $domain, $locale));
            }
        }

        $templates = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root . '/templates', FilesystemIterator::SKIP_DOTS),
        );
        $pattern = '~[\'"](?<key>[A-Za-z][A-Za-z0-9_.-]*)[\'"]\s*\|\s*trans\b~';

        foreach ($templates as $template) {
            if (!$template->isFile() || !str_ends_with($template->getFilename(), '.twig')) {
                continue;
            }

            $content = file_get_contents($template->getPathname());
            self::assertNotFalse($content, 'Unable to read Twig template: ' . $template->getPathname());
            preg_match_all($pattern, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

            foreach ($matches as $match) {
                $key = $match['key'][0];
                $domain = 'messages';
                $argumentsOffset = $match[0][1] + strlen($match[0][0]);
                $arguments = substr($content, $argumentsOffset, 160);
                if (preg_match('~^\(\s*\{\s*\}\s*,\s*[\'"](?<domain>[A-Za-z0-9_.-]+)[\'"]\s*\)~', $arguments, $domainMatch)) {
                    $domain = $domainMatch['domain'];
                }
                self::assertArrayHasKey(
                    $domain,
                    $catalogs,
                    sprintf('Unknown translation domain "%s" in %s.', $domain, $template->getPathname()),
                );

                foreach (self::LOCALES as $locale) {
                    self::assertArrayHasKey(
                        $key,
                        $catalogs[$domain][$locale],
                        sprintf('Missing %s translation key "%s" in %s.', $locale, $key, $template->getPathname()),
                    );
                }
            }
        }
    }

    public function testLiteralPhpTranslationReferencesExistInEveryLocale(): void
    {
        $root = dirname(__DIR__, 3);
        $catalogs = [];
        foreach (self::LOCALES as $locale) {
            $catalogs[$locale] = $this->flatten($this->loadCatalog($root, 'messages', $locale));
        }

        $paths = [
            'src/Shared/UI/Http/ApiErrorLocalizer.php',
            'src/Shared/UI/Http/ApiExceptionSubscriber.php',
            'src/Media/UI/Http/MediaController.php',
            'src/Recipe/UI/Http/RecipeCoverMediaController.php',
            'src/Recipe/UI/Http/RecipeEditorialController.php',
            'src/Recipe/UI/Http/EditorialUiController.php',
            'src/User/UI/Http/AccountSecurityController.php',
            'src/User/UI/Http/PasswordRecoveryController.php',
            'src/User/UI/Http/EmailVerificationController.php',
        ];
        $patterns = [
            '~->trans\\(\\s*[\'"](?<key>[A-Za-z][A-Za-z0-9_.-]*)[\'"]~',
            '~->translate\\(\\s*\\$request\\s*,\\s*[\'"](?<key>[A-Za-z][A-Za-z0-9_.-]*)[\'"]~',
            '~[\'"](?<key>api_error\\.[A-Za-z0-9_.-]+)[\'"]~',
            '~[\'"](?<key>(?:account_security|auth_flow|registration|api_error|editorial|profile)\.[A-Za-z0-9_.-]+)[\'"]~',
        ];

        foreach ($paths as $path) {
            $content = file_get_contents($root . '/' . $path);
            self::assertNotFalse($content, 'Unable to read PHP source: ' . $path);
            foreach ($patterns as $pattern) {
                preg_match_all($pattern, $content, $matches, PREG_SET_ORDER);
                foreach ($matches as $match) {
                    foreach (self::LOCALES as $locale) {
                        self::assertArrayHasKey(
                            $match['key'],
                            $catalogs[$locale],
                            sprintf('Missing %s PHP translation key "%s" in %s.', $locale, $match['key'], $path),
                        );
                    }
                }
            }
        }
    }

    public function testUserCheckerStatusMessagesExistInEverySecurityLocale(): void
    {
        $root = dirname(__DIR__, 3);
        $source = file_get_contents($root . '/src/User/Infrastructure/Security/FarturaUserChecker.php');
        self::assertNotFalse($source, 'Unable to read the user checker.');

        $keys = ['Account is disabled.', 'Email is not verified.'];
        foreach ($keys as $key) {
            self::assertStringContainsString(
                "new CustomUserMessageAccountStatusException('" . $key . "')",
                $source,
            );
        }

        foreach (self::LOCALES as $locale) {
            $catalog = $this->flatten($this->loadCatalog($root, 'security', $locale));
            foreach ($keys as $key) {
                self::assertArrayHasKey(
                    $key,
                    $catalog,
                    sprintf('Missing %s security translation for user-checker message "%s".', $locale, $key),
                );
            }
        }
    }

    public function testCriticalAccountAndRecoveryTemplatesDoNotContainHardcodedVisibleCopy(): void
    {
        $root = dirname(__DIR__, 3);
        $paths = [
            'templates/security/account.html.twig',
            'templates/security/privacy.html.twig',
            'templates/security/password_reset.html.twig',
            'templates/security/password_reset_request.html.twig',
            'templates/security/email_verification_request.html.twig',
            'templates/security/email_verified.html.twig',
            'templates/security/token_expired.html.twig',
            'templates/registration/register.html.twig',
            'templates/components/_pagination.html.twig',
        ];

        foreach ($paths as $path) {
            $content = file_get_contents($root . '/' . $path);
            self::assertNotFalse($content, 'Unable to read template: ' . $path);
            $content = preg_replace('~\\{% block robots %\\}.*?\\{% endblock %\\}~s', '', $content);
            self::assertNotNull($content);
            $withoutTwig = preg_replace('~\\{\\{.*?\\}\\}|\\{%.*?%\\}~s', '', $content);
            self::assertNotNull($withoutTwig);
            $visibleText = html_entity_decode(strip_tags($withoutTwig), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $visibleText = str_replace('Fartura', '', $visibleText);

            self::assertDoesNotMatchRegularExpression(
                '/[A-Za-zÀ-ÿ]{2,}/u',
                $visibleText,
                sprintf('Untranslated visible copy found in %s.', $path),
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function loadCatalog(string $root, string $domain, string $locale): array
    {
        $catalog = Yaml::parseFile(sprintf('%s/translations/%s.%s.yaml', $root, $domain, $locale));
        self::assertIsArray($catalog);

        return $catalog;
    }

    /**
     * @param array<string, mixed> $catalog
     *
     * @return array<string, string>
     */
    private function flatten(array $catalog, string $prefix = ''): array
    {
        $result = [];
        foreach ($catalog as $key => $value) {
            $path = '' === $prefix ? (string) $key : $prefix . '.' . $key;
            if (is_array($value)) {
                $result += $this->flatten($value, $path);
                continue;
            }

            self::assertIsScalar($value, sprintf('Translation value for "%s" must be scalar.', $path));
            $result[$path] = (string) $value;
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private function placeholders(string $message): array
    {
        preg_match_all('/%[A-Za-z0-9_.-]+%/', $message, $matches);
        $placeholders = $matches[0];
        sort($placeholders, SORT_STRING);

        return $placeholders;
    }
}
