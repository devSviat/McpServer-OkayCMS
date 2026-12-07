<?php

namespace Okay\Modules\Sviat\McpServer\Helpers;

use Okay\Core\EntityFactory;
use Okay\Core\Languages;

/**
 * Читачі тримають $entityFactory й $languages; resetLanguageCaches() скидає кеші сутностей,
 * що зберігають дерево разом із мовою.
 */
trait RunsInLanguage
{
    private EntityFactory $entityFactory;
    private Languages $languages;

    abstract private function resetLanguageCaches(): void;

    /**
     * Мова в core — глобальний стан (і сесія): ставимо на час читання й повертаємо назад.
     * Дерево категорій кешується в сутності разом із мовою, тож після повернення скидаємо кеш.
     *
     * @template T
     * @param callable(): T $read
     * @return T
     */
    private function inLanguage(?int $langId, callable $read): mixed
    {
        $previous = $this->languages->getLangId();
        if ($langId === null || $langId === $previous) {
            return $read();
        }
        if ($previous === null) {
            throw new \InvalidArgumentException('Languages are not configured in this shop; omit "lang"');
        }

        $previousSession = $_SESSION['lang_id'] ?? null;
        $this->languages->setLangId($langId);
        try {
            $this->resetLanguageCaches();
            return $read();
        } finally {
            $this->languages->setLangId((int) $previous);
            if ($previousSession === null) {
                unset($_SESSION['lang_id']);
            } else {
                $_SESSION['lang_id'] = $previousSession;
            }
            $this->resetLanguageCaches();
        }
    }
}
