<div class="fi-pp-unofficial">
    <div class="fi-pp-unofficial__inner">
        <div class="fi-pp-unofficial__icon">
            <x-filament::icon
                icon="heroicon-o-exclamation-triangle"
                class="h-8 w-8"
            />
        </div>

        <div class="fi-pp-unofficial__body">
            <div class="fi-pp-unofficial__badges">
                <span class="fi-pp-badge fi-pp-badge--solid">Unverified installation</span>
                <span class="fi-pp-badge fi-pp-badge--outline">Not Covered by EgyptDev.ru Support</span>
                @if ($this->isDomainVerified())
                    <span class="fi-pp-badge fi-pp-badge--outline-success">Domain is verified</span>
                @else
                    <span class="fi-pp-badge fi-pp-badge--outline">Unregistered Domain</span>
                @endif
            </div>

            <h2 class="fi-pp-unofficial__title">
                Unverified installation
            </h2>

            <div class="fi-pp-status-copy fi-pp-status-copy--compact">
                <p class="fi-pp-status-copy__text">
                    This installation could not be verified as a known EgyptDev.ru deployment
                    of this product. No EgyptDev.ru support coverage applies while the
                    installation remains unverified.
                </p>

                <p class="fi-pp-status-copy__text">
                    If this is a <strong>proprietary system developed by EgyptDev.ru</strong>,
                    an unverified installation may indicate an unauthorized or illegal copy.
                    Immediate action is required: use of the software must follow the applicable
                    Proprietary Software License Agreement or Contract. If you believe this status
                    is shown in error, contact EgyptDev.ru Studio without delay using the contact
                    details below or in your contract.
                </p>

                <p class="fi-pp-status-copy__text">
                    If this is a <strong>pure Filament installation</strong> (not a proprietary
                    system developed by EgyptDev.ru), this status
                    <strong>does not affect the functionality of the software</strong>.
                </p>
            </div>

            <p class="fi-pp-unofficial__meta">
                Host checked:
                <span class="fi-pp-mono">{{ request()->getHost() }}</span>
            </p>

            <p class="fi-pp-contact">
                Contact:
                <a href="mailto:info@egyptdev.ru">info@egyptdev.ru</a>
            </p>
        </div>
    </div>
</div>
