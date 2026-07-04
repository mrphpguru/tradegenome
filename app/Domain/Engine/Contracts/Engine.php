<?php

namespace App\Domain\Engine\Contracts;

use App\Domain\Engine\EngineManifest;

/**
 * A deterministic fact engine (docs/engine-platform/01_ENGINE_CONTRACT.md). The single abstraction that
 * makes Price Structure, Option Structure and every future engine uniform to the platform. An Engine
 * *declares itself* (namespace + manifest); it does NOT re-route detection/store/query through this
 * interface — those keep working exactly as they do. This is the extraction that makes an engine a
 * registered, discoverable first-class thing without changing any behaviour (Platform Stability Rule 18).
 */
interface Engine
{
    /** The UTQL prefix + fact-type root, e.g. 'price', 'option'. */
    public function namespace(): string;

    public function manifest(): EngineManifest;
}
