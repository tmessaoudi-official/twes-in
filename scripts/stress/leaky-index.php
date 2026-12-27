<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

// The leak the load script's judge must see (scripts/stress/leaky.compose.yaml): the application as it is, its kernel
// keeping 64 KB of every request it answers. Never in an image: it is mounted over public/index.php for that run alone.

use App\Kernel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context) {
    return new class($context['APP_ENV'], (bool) $context['APP_DEBUG']) extends Kernel {
        /** @var list<string> */
        private array $kept = [];

        public function handle(Request $request, int $type = HttpKernelInterface::MAIN_REQUEST, bool $catch = true): Response
        {
            $this->kept[] = str_repeat(chr(count($this->kept) % 256), 65536);

            return parent::handle($request, $type, $catch);
        }

        /** The container the image was built with, which is named after the kernel's class. */
        protected function getContainerClass(): string
        {
            return 'App_KernelProdContainer';
        }
    };
};
