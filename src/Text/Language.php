<?php
/**
 * @package   awf
 * @copyright Copyright (c)2014-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   GNU GPL version 3 or later
 */

namespace Awf\Text;

use Awf\Container\Container;
use Awf\Container\ContainerAwareInterface;
use Awf\Container\ContainerAwareTrait;
use Awf\Filesystem\File;
use Awf\Mvc\Factory;
use Awf\User\UserInterface;
use Awf\Utils\ParseIni;

/**
 * Class Language
 *
 * Internationalisation class for Awf applications: loads INI language files and translates language keys.
 *
 * ### Language file naming convention
 *
 * A language file MUST be named after the full BCP 47 language code of the language it contains, followed by a
 * lowercase `.ini` extension, e.g. `el-GR.ini`.
 *
 * The full BCP 47 language code consists of the lowercase, two–letter ISO 639-1 language code (`el`), a dash, and the
 * UPPERCASE, two–letter ISO 3166-1 alpha-2 country code (`GR`). The country part is NOT optional, and the casing of
 * both parts is significant — this is the same convention Joomla! uses, and we follow it deliberately.
 *
 * Therefore, `el-GR.ini` is the one and only correct spelling of a Greek (Greece) language file. All of `el.ini`,
 * `el-gr.ini`, `EL-GR.ini`, `EL.ini`, `EL-gr.ini` and `el-GR.INI` are WRONG. They are not supported, and the language
 * they contain will either be ignored, or be picked up under a language code which does not match what the browser
 * asks for.
 *
 * ### Language directory layout
 *
 * Language files live either directly in the application's language directory:
 *
 * ```
 * language/el-GR.ini
 * language/en-GB.ini
 * ```
 *
 * or in one directory per language, named after the language it contains:
 *
 * ```
 * language/el-GR/el-GR.ini
 * language/en-GB/en-GB.ini
 * ```
 *
 * Both layouts are understood, and they can be mixed in the same language directory. Moreover, either layout may be
 * nested inside a directory named after the application, e.g. `language/myapp/el-GR.ini` or
 * `language/myapp/el-GR/el-GR.ini`. If a directory named after the application exists, it is used to the exclusion of
 * the language directory itself.
 *
 * @package Awf\Text
 */
class Language implements ContainerAwareInterface
{
	use ContainerAwareTrait;

	/** @var   array  The cache of translation strings */
	private $strings = [];

	/** @var   array[callable]  Callables to use to process translation strings after loading them */
	private $iniProcessCallbacks = [];

	private $langCode = null;

	/**
	 * Public constructor
	 *
	 * @param   Container  $container  The container of the application we belong in.
	 *
	 * @since   1.1.0
	 */
	public function __construct(Container $container)
	{
		$this->setContainer($container);
	}

	/**
	 * @param   string|null          $langCode      Language code to load, NULL for auto-detection
	 * @param   string|null          $languagePath  The path where language files are stored, NULL for default
	 * @param   bool                 $overwrite     Overwrite already loaded keys?
	 * @param   bool                 $useDefault    Load the default language for missing keys?
	 * @param   callable|callable[]  $callbacks     Post-processing callbacks
	 *
	 * @return  void
	 * @since   1.2.0
	 */
	public function loadLanguage(
		?string $langCode = null, ?string $languagePath = null, bool $overwrite = true, bool $useDefault = true,
		$callbacks = []
	): void
	{
		$defaultLanguage = $this->getContainer()->appConfig->get('language', 'en-GB') ?: 'en-GB';
		$languagePath    = $languagePath ?: $this->getContainer()->languagePath;
		$langCode        = $langCode ?? $this->detectLanguage($languagePath);

		if ($useDefault && $langCode !== $defaultLanguage)
		{
			$this->loadLanguage($defaultLanguage, $languagePath, false, false, $callbacks);
		}

		$appName  = $this->getContainer()->application_name;
		$filename = array_reduce(
			[
				// langPath/MyApp/en-GB.ini
				$languagePath . '/' . strtolower($appName) . '/' . $langCode . '.ini',
				// langPath/MyApp/en-GB/en-GB.ini
				$languagePath . '/' . strtolower($appName) . '/' . $langCode . '/' . $langCode . '.ini',
				// langPath/en-GB.ini
				$languagePath . '/' . $langCode . '.ini',
				// langPath/en-GB/en-GB.ini
				$languagePath . '/' . $langCode . '/' . $langCode . '.ini',
			],
			function (?string $carry, string $filename) {
				if ($carry !== null)
				{
					return $carry;
				}

				if (!@file_exists($filename) || !@is_readable($filename))
				{
					return null;
				}

				return $filename;
			}
		);

		if (is_null($filename))
		{
			return;
		}

		$rawText = @file_get_contents($filename);

		if ($rawText === false)
		{
			return;
		}

		// Fix the wrong quotes (`"_QQ_"`) used by third party translation environments
		$rawText   = str_replace('\\"_QQ_\\"', '\"', $rawText);
		$rawText   = str_replace('\\"_QQ_"', '\"', $rawText);
		$rawText   = str_replace('"_QQ_\\"', '\"', $rawText);
		$rawText   = str_replace('"_QQ_"', '\"', $rawText);
		$rawText   = str_replace('\\"', '"', $rawText);
		$strings   = ParseIni::parse_ini_file($rawText, false, true);
		$callbacks = is_array($callbacks) ? $callbacks : [$callbacks];

		foreach (array_filter($callbacks) as $callback)
		{
			$ret = call_user_func($callback, $filename, $strings);

			if ($ret === false)
			{
				return;
			}

			if (is_array($ret))
			{
				$strings = $ret;
			}
		}

		if ($overwrite)
		{
			$this->langCode = $langCode;
			$this->strings  = array_merge($this->strings, $strings);
		}
		else
		{
			$this->strings = array_merge($strings, $this->strings);
		}
	}

	/**
	 * Does a translation key exist?
	 *
	 * @param   string  $key  The key to check
	 *
	 * @return  boolean
	 * @since   1.2.0
	 */
	public function hasKey(string $key): bool
	{
		return array_key_exists(strtoupper($key), $this->strings);
	}

	/**
	 * Translate a string
	 *
	 * @param   string   $key                   Language key
	 * @param   boolean  $jsSafe                Make the result javascript safe. Mutually exclusive with
	 *                                          $interpretBackSlashes.
	 * @param   boolean  $interpretBackSlashes  Interpret \t and \n. Mutually exclusive with $jsSafe.
	 *
	 * @return  string  Human-readable string
	 * @since   1.2.0
	 */
	public function text(string $key, bool $jsSafe = false, bool $interpretBackSlashes = true): string
	{
		$key    = strtoupper($key);
		$string = $this->strings[$key] ?? $key;

		if ($jsSafe)
		{
			return addslashes($string);
		}

		if ($interpretBackSlashes && (strpos($string, '\\') !== false))
		{
			return str_replace(['\\\\', '\t', '\n'], ["\\", "\t", "\n"], $string);
		}

		return $string;
	}

	/**
	 * Passes a string through sprintf.
	 *
	 * Note that this method can take a mixed number of arguments as for the sprintf function.
	 *
	 * @param   string|null  $string        The key of the format string
	 * @param   mixed        ...$arguments  The values to use with sprintf
	 *
	 * @return  string  The translated strings
	 * @since   1.2.0
	 */
	public function sprintf(?string $string, ...$arguments): string
	{
		try
		{
			return sprintf($this->text($string), ...$arguments);
		}
		catch (\Throwable $e)
		{
			return 'BAD TRANSLATION. LANGUAGE KEY “' . $string
			       . '” HAS THE WRONG NUMBER OR KIND OF VALUE ARGUMENTS.';
		}
	}

	/**
	 * Special case of sprintf for a single integer argument handling plural strings.
	 *
	 * Say that the $string is 'FOOBAR' and the $count is 5. This method will first try to find 'FOOBAR_5' and use it
	 * with the sprintf() method. If the 'FOOBAR_5' key does not exist, it will use the sprintf method with the key
	 * 'FOOBAR'.
	 *
	 * This is typically used in language files like so:
	 *
	 * ```ini
	 * EXAMPLE_APPLES_N="%d apples have been eaten."
	 * EXAMPLE_APPLES_N_1="One apple has been eaten."
	 * ```
	 *
	 * In some languages the declension of nouns changes depending on their number, e.g. you may have a different
	 * declension for 0 items, 1-4 items, 5-9 items, and 10 or more items. This can also be dealt with by creating
	 * the _1, and _5, _6, ..., _9 language strings.
	 *
	 * @param   string  $string  The (base) translation key to use
	 * @param   int     $count   The count of items
	 *
	 * @return  string  The human-readable, translated string
	 * @since   1.2.0
	 */
	public function plural(string $string, int $count = 0)
	{
		$altKey = $string . '_' . $count;

		return $this->sprintf($this->hasKey($altKey) ? $altKey : $string, $count);
	}

	/**
	 * Find the best language for a user.
	 *
	 * The returned language is, by order of preference:
	 *
	 * - User profile (the `language` user configuration parameter, if set)
	 * - Browser settings
	 * - Default site language (the `language` application configuration parameter, if set)
	 * - English (United Kingdom)
	 *
	 * @param   string|null         $languagePath  The language path to use
	 * @param   UserInterface|null  $user          User to look up languages for. NULL for the current user.
	 *
	 * @return  string|null  A language code, NULL if there is no good match.
	 * @since   1.2.0
	 */
	public function detectLanguage(?string $languagePath, ?UserInterface $user = null): ?string
	{
		// If there is a session started and a logged-in user, their language setting is our primary preference.
		if ($this->getContainer()->session->isStarted())
		{
			try
			{
				$user = $user ?? $this->getContainer()->userManager->getUser();
			}
			catch (\Exception $e)
			{
				// The user cannot be loaded, e.g. the database is down. We still need a language, if only to display that error.
			}
		}

		if ($user instanceof UserInterface)
		{
			$language = $user->getId() ? $user->getParameters()->get('language') : null;
		}
		else
		{
			$language = null;
		}

		// The secondary fallback is the language set in the user's browser.
		$language = $language ?? $this->detectLanguageFromBrowser($languagePath);

		// The tertiary fallback is the application-wide language.
		$language = $language ?? $this->getContainer()->appConfig->get('language');

		// Finally, we fall back to English (United Kingdom)
		return $language ?? 'en-GB';
	}

	/**
	 * The last loaded language code
	 *
	 * @return  null
	 * @since   1.2.0
	 */
	public function getLangCode()
	{
		return $this->langCode;
	}

	/**
	 * Returns the weighted list of accepted language given the content of the `Accept-Language` HTTP header.
	 *
	 * The header content is in the format `fr-ch;q=0.3, da, en-us;q=0.8, en;q=0.5, fr;q=0.3`. If omitted, we use the
	 * Accept-Language header passed through the `$_SERVER` superglobal.
	 *
	 * IMPORTANT: We only expect a value to be passed during unit testing. In regular use the parameter is NULL to force
	 * automatic detection from the browser-provided HTTP header.
	 *
	 * It is possible for the language code to be a star (`*`). This is replaced with the $defaultLanguage.
	 *
	 * If the $defaultLanguage is not present, it is added with a minimal 0.001 weight as a "last resort".
	 *
	 * @param   string|null  $acceptLanguage  The content of the `Accept-Language` HTTP header to parse.
	 * @param   string|null  $defaultLanguage The default language to use, see above.
	 *
	 * @return  array|float[]  Key is BCP 47 language code, value is the weight 0 to 1. Sorted by weight descending.
	 * @link    https://developer.mozilla.org/en-US/docs/Web/HTTP/Reference/Headers/Accept-Language
	 * @since   1.2.2
	 */
	private function getAcceptedLanguages(?string $acceptLanguage = null, ?string $defaultLanguage = null): array
	{
		// Default return if all else fails.
		$defaultLanguage ??= $this->getContainer()->appConfig->get('language', 'en-GB') ?: 'en-GB';
		$defaultLanguage = strtolower($defaultLanguage);
		$defaultLanguageList = [$defaultLanguage => 1.0];

		// If no accept language string passed, get from server environment
		$acceptLanguage ??= $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '';

		// Normalise
		$acceptLanguage = strtolower(trim($acceptLanguage ?: ''));

		// If it's empty, we don't have a preference order from the browser.
		if (empty($acceptLanguage))
		{
			return $defaultLanguageList;
		}

		// Convert to an array, e.g. `['fr-ch;q=0.3', 'da', 'en-us;q=0.8', 'en;q=0.5', 'fr;q=0.3']`.
		$rawList = array_map('trim', explode(',', $acceptLanguage));

		// We must have at least one item on the list...
		if (empty($rawList))
		{
			return $defaultLanguageList;
		}

		$ret = [];

		foreach ($rawList as $item)
		{
			// Parse the item (e.g. `en-us;q=0.8`) to a BCP 47 language (`en-us`) and a possible quality code (`q=0.8`).
			$parts  = explode(';', $item, 2);
			$lang   = trim($parts[0] ?? '');
			$qParam = trim($parts[1] ?? '');

			// If no BCP 47 language code was found, skip over this item.
			if (empty($lang))
			{
				continue;
			}

			// If the language code is star (`*`), replace it with $defaultLanguage BUT ONLY if it's not already present.
			if ($lang === '*')
			{
				if (isset($ret[$defaultLanguage]))
				{
					continue;
				}

				$lang = $defaultLanguage;
			}

			// If the quality param is empty or does not start with `q=`, assume the weight is 1.0.
			if (substr($qParam ?? '', 0, 2) !== 'q=')
			{
				$ret[$lang] = 1.0;

				continue;
			}

			// Parse the weight and clamp it to the range 0-1 inclusive.
			$q = @floatval(trim(substr($qParam, 2)));
			$q = min(max(0.0, $q), 1.0);

			// If the weight is less than 0.001 it's effectively 0, i.e. "do not use".
			if ($q < 0.001)
			{
				continue;
			}

			$ret[$lang] = $q;
		}

		// If we have at least one language other than $defaultLanguage, add it with a minimum weight (fallback).
		if (!empty($ret) && !isset($ret[$defaultLanguage]))
		{
			$ret[$defaultLanguage] = 0.001;
		}

		// Sort the array by weight descending.
		arsort($ret, SORT_NUMERIC);

		return $ret ?: $defaultLanguageList;
	}

	/**
	 * Get the languages known to the application by iterating the application's language folder.
	 *
	 * Both directory layouts documented in this class' docblock are detected: a language file sitting directly in the
	 * language directory (`el-GR.ini`), and a language directory containing the language file named after itself
	 * (`el-GR/el-GR.ini`). A language provided in both layouts is only reported once. A subdirectory which does not
	 * contain the INI file named after itself is not a language directory and is ignored, which is what tells a language
	 * directory apart from, say, a `media` directory.
	 *
	 * The language code is taken verbatim from the file, or directory, name, so anything which does not follow the
	 * naming convention will yield a language code which no browser will ever ask for. Files with an uppercase or mixed
	 * case extension, e.g. `el-GR.INI`, must likewise not be used: they are matched by the extension check, but their
	 * extension is not stripped, resulting in the nonsensical language code `el-GR.INI`.
	 *
	 * @param   string|null  $languagePath
	 *
	 * @return  array
	 * @since   1.2.2
	 */
	private function getKnownLanguages(?string $languagePath): array
	{
		$languagePath = $languagePath ?: $this->getContainer()->languagePath;
		$baseName     = $languagePath . '/' . strtolower($this->getContainer()->application_name) . '/';

		if (!@is_dir($baseName))
		{
			$baseName = $languagePath . '/';
		}

		if (!@is_dir($baseName))
		{
			return [];
		}

		try
		{
			$di = new \DirectoryIterator($baseName);
		}
		catch (\Exception $e)
		{
			return [];
		}

		$ret = [];

		/** @var \DirectoryIterator $file */
		foreach ($di as $file)
		{
			if ($file->isDot())
			{
				continue;
			}

			// Flat layout: the language file itself, e.g. `.../el-GR.ini`.
			if ($file->isFile())
			{
				if (strtolower($file->getExtension() ?? '') !== 'ini')
				{
					continue;
				}

				$ret[] = $file->getBasename('.ini');

				continue;
			}

			// One directory per language: a directory named after the language, e.g. `.../el-GR/el-GR.ini`.
			if ($file->isDir())
			{
				$langCode = $file->getFilename();
				$iniFile  = $file->getPathname() . '/' . $langCode . '.ini';

				// A directory is only a language directory if it contains the INI file named after itself. This is what
				// tells a language directory apart from any other directory, e.g. a `media` or an `overrides` one.
				if (@is_file($iniFile) && @is_readable($iniFile))
				{
					$ret[] = $langCode;
				}
			}
		}

		// A language may exist in both layouts; it is still just the one language.
		$ret = array_unique($ret);

		sort($ret);

		return $ret;
	}

	/**
	 * Given a weighted list of accepted languages and a list of known languages, find the most relevant language which
	 * is in both arrays. Unlike shifting from an array intersection, this works by doing a partial language match. For
	 * example, the accepted language `el` will match the known language `el-GR`.
	 *
	 * The accepted language ranges are examined in the order they are given, i.e. by descending quality (q) value, and
	 * the first one we can satisfy wins. A range is matched as-is; it is never broadened to its primary language subtag.
	 * This is what RFC 9110 §12.5.4 requires:
	 *
	 * - A range which carries a region, e.g. `en-US`, may only be satisfied by that exact language code. If we do not
	 *   know about `en-US` we move on to the next range; we may NOT serve `en-GB` in its place.
	 * - A range which the client sent region-less, e.g. `en`, is a request for _any_ locale of that language, so it is
	 *   satisfied by the first locale of it we know about. Since $knownLanguages is sorted ascending that is the
	 *   lexicographically first one, e.g. `en-GB` rather than `en-US`.
	 *
	 * Hence, given the known languages `en-GB` and `en-US`, the header `en-US,en;q=0.9` returns `en-US` (the exact match
	 * outranks the catch-all), whereas `en,en-US;q=0.9` returns `en-GB` (the client told us it prefers _any_ English
	 * over `en-US` specifically, so it gets the first English we have).
	 *
	 * The RFC's own examples imply that the less specific language range should carry the lower q value, which is what
	 * most browsers do. Clients which do not (Microsoft Edge being the notable offender) will therefore be served an
	 * arbitrary, if lexicographically predictable, locale of their preferred language.
	 *
	 * @param   array  $acceptedLanguages
	 * @param   array  $knownLanguages
	 *
	 * @return string|null
	 * @since   1.2.2
	 */
	private function findMostRelevantLanguage(array $acceptedLanguages, array $knownLanguages): ?string
	{
		if (empty($acceptedLanguages))
		{
			return null;
		}

		if (empty($knownLanguages))
		{
			return null;
		}

		// Create a map of acceptable language ranges to the actual language code used in the application.
		$langMap = [];

		foreach ($knownLanguages as $item)
		{
			// The full, lowercase BCP 47 language code, e.g. `en-gb` for the known language `en-GB`.
			$bcp47 = strtolower($item);
			// The primary language subtag, e.g. `en` for the known language `en-GB`. Since $knownLanguages is sorted
			// ascending, the first locale of each language wins, e.g. `en` maps to `en-GB` and not to `en-US`.
			$lang = explode('-', $bcp47, 2)[0];

			if (!isset($langMap[$lang]))
			{
				$langMap[$lang] = $item;
			}

			if (!isset($langMap[$bcp47]))
			{
				$langMap[$bcp47] = $item;
			}
		}

		// Walk through the accepted language ranges, in order of preference, and return the first one we can satisfy.
		//
		// We deliberately match each range as-is, without broadening it to its primary language subtag. A range with a
		// region (`en-us`) may only be satisfied by that exact language code; only a range the client actually sent
		// region-less (`en`) may be satisfied by an arbitrary locale of that language, courtesy of the primary subtag
		// keys we added to $langMap above.
		foreach (array_keys($acceptedLanguages) as $item)
		{
			$bcp47 = strtolower($item);

			if (isset($langMap[$bcp47]))
			{
				return $langMap[$bcp47];
			}
		}

		return null;
	}

	/**
	 * Detect the best matching language from the browser settings.
	 *
	 * @param   string|null  $languagePath  The path we're going to be looking for language files in.
	 *
	 * @return  string|null  The detected language. NULL if there are no matches, or we hit an error.
	 * @since   1.2.0
	 */
	private function detectLanguageFromBrowser(?string $languagePath): ?string
	{
		$acceptedLanguages = $this->getAcceptedLanguages();
		$knownLanguages    = $this->getKnownLanguages($languagePath);

		return $this->findMostRelevantLanguage($acceptedLanguages, $knownLanguages);
	}

}