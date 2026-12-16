<x-filament-panels::page>
    @php
        $details = fn ($resource, $id) => $resource::getUrl('index', ['tableAction' => 'details', 'tableActionRecord' => $id]);
    @endphp
    <nav class="plx-day-toolbar" aria-label="Быстрые действия">
        <div class="plx-day-primary">
            @if(isset($resources['заказ']) && $resources['заказ']::canCreate())
                <x-filament::button tag="a" :href="$resources['заказ']::getUrl('index', ['action' => 'create'])" icon="heroicon-m-plus">Создать заказ</x-filament::button>
            @endif
            @if(isset($resources['сделку']) && $resources['сделку']::canCreate())
                <x-filament::button tag="a" :href="$resources['сделку']::getUrl('index', ['action' => 'create'])" color="gray" icon="heroicon-o-plus">Создать сделку</x-filament::button>
            @endif
            @if(isset($resources['задачу']) && $resources['задачу']::canCreate())
                <x-filament::button tag="a" :href="$resources['задачу']::getUrl('index', ['action' => 'create'])" color="gray" icon="heroicon-o-plus">Создать задачу</x-filament::button>
            @endif
        </div>
        <div class="plx-day-secondary">
            @foreach($resources as $noun => $resource)
                @if($noun !== 'задачу')
                    <x-filament::link color="gray" :href="$resource::getUrl()">Открыть {{ $noun }}</x-filament::link>
                @endif
                @if($noun === 'клиента' && $resource::canCreate())
                    <x-filament::link color="gray" :href="$resource::getUrl('index', ['action' => 'create'])">Создать клиента</x-filament::link>
                @endif
            @endforeach
        </div>
    </nav>
    <div @class(['plx-day-summary', 'plx-day-summary-sales' => $withoutAction !== null]) aria-label="Краткий обзор">
        <a href="{{ $resources['задачу']::getUrl() }}" class="plx-day-stat plx-stat-blue">
            <span class="plx-day-stat-label">
                <x-filament::icon icon="heroicon-o-calendar-days" class="text-info-700 dark:text-info-300" aria-hidden="true" />
                Задачи на сегодня
            </span>
            <strong class="plx-day-stat-number">{{ $today->count() }}{{ $today->count() === 8 ? '+' : '' }}</strong>
            <span class="plx-day-stat-help">В текущем обзоре</span>
        </a>
        <a href="{{ $resources['задачу']::getUrl() }}" class="plx-day-stat plx-stat-red">
            <span class="plx-day-stat-label">
                <x-filament::icon icon="heroicon-o-clock" class="text-danger-700 dark:text-danger-300" aria-hidden="true" />
                Просроченные
            </span>
            <strong class="plx-day-stat-number">{{ $late->count() }}{{ $late->count() === 8 ? '+' : '' }}</strong>
            <span class="plx-day-stat-help">В текущем обзоре</span>
        </a>
        @if(isset($resources['заказ']))
            <a href="{{ $resources['заказ']::getUrl() }}" class="plx-day-stat plx-stat-green">
                <span class="plx-day-stat-label">
                    <x-filament::icon icon="heroicon-o-clipboard-document-list" class="text-success-700 dark:text-success-300" aria-hidden="true" />
                    Заказы в работе
                </span>
                <strong class="plx-day-stat-number">{{ $orders->count() }}{{ $orders->count() === 8 ? '+' : '' }}</strong>
                <span class="plx-day-stat-help">В текущем обзоре</span>
            </a>
        @endif
        @if($withoutAction !== null)
            <div class="plx-day-stat plx-stat-violet">
                <span class="plx-day-stat-label">
                    <x-filament::icon icon="heroicon-o-briefcase" class="text-primary-700 dark:text-primary-300" aria-hidden="true" />
                    Активные сделки
                </span>
                <strong class="plx-day-stat-number">{{ $activeDealCount }}</strong>
                <span class="plx-day-stat-help">Все мои активные сделки</span>
            </div>
            <a href="#deals-without-action" class="plx-day-stat plx-stat-amber">
                <span class="plx-day-stat-label">
                    <x-filament::icon icon="heroicon-o-exclamation-triangle" class="text-orange-700 dark:text-orange-300" aria-hidden="true" />
                    Сделки без действий
                </span>
                <strong class="plx-day-stat-number">{{ $withoutAction->total() }}</strong>
                <span class="plx-day-stat-help">Нет задачи со сроком</span>
            </a>
        @endif
    </div>
    <div class="day-sections">
        @foreach([['Задачи на сегодня', $today, 'На сегодня задач нет'], ['Просроченные задачи', $late, 'Просроченных задач нет']] as [$heading, $tasks, $empty])
            <x-filament::section :heading="$heading">
                <ul class="day-list">
                    @forelse($tasks as $task)
                        <li wire:key="task-{{ $loop->parent->index }}-{{ $task->id }}">
                            <x-filament::link :href="$details($resources['задачу'], $task->id)">{{ $task->title }}</x-filament::link>
                            <p @class(['day-late' => $loop->parent->index === 1])>{{ $task->due_at->format('d.m.Y H:i') }} · <x-filament::badge :color="\App\Filament\CrmTableUi::color($task->status)">{{ \App\Filament\CrmForms::taskStatuses()[$task->status] }}</x-filament::badge></p>
                            @foreach([['клиента',$task->client_name,$task->client_id], ['сделку',$task->deal_title,$task->deal_id], ['заказ',$task->visible_order ? 'Заказ № '.$task->visible_order : null,$task->visible_order]] as [$type,$name,$id])
                                @if($name)<x-filament::link color="gray" :href="$details($resources[$type],$id)">{{ $name }}</x-filament::link>@endif
                            @endforeach
                            <x-filament::button size="sm" color="gray" wire:click="complete({{ $task->id }})" wire:loading.attr="disabled">Завершить</x-filament::button>
                        </li>
                    @empty <li class="plx-empty">{{ $empty }}</li> @endforelse
                </ul>
                <x-filament::link :href="$resources['задачу']::getUrl()">Все задачи</x-filament::link>
            </x-filament::section>
        @endforeach
        <x-filament::section heading="Заказы в работе">
            <ul class="day-list">
                @forelse($orders as $order)
                    <li>
                        <x-filament::link :href="$details($resources['заказ'],$order->id)">№ {{ $order->id }} · {{ $order->client_name ?? 'Клиент не указан' }} · {{ $order->product ?? 'Без позиций' }}</x-filament::link>
                        <div class="plx-day-order-meta">
                            <x-filament::badge :color="\App\Filament\CrmTableUi::color($order->status)">{{ \App\Filament\CrmForms::orderStatuses()[$order->status] }}</x-filament::badge>
                            <span>Срок производства: {{ $order->due_at?->format('d.m.Y') ?? 'не указан' }}</span>
                        </div>
                        <p>Ответственный: {{ auth()->user()->name }}</p>
                    </li>
                @empty <li class="plx-empty">У вас нет активных заказов</li> @endforelse
            </ul>
            <x-filament::link :href="$resources['заказ']::getUrl()">Все заказы</x-filament::link>
        </x-filament::section>
        @if($withoutAction !== null)
            <x-filament::section id="deals-without-action" heading="Сделки без следующего действия">
                <ul class="day-list plx-day-deals">
                    @forelse($withoutAction as $deal)
                        <li wire:key="deal-without-action-{{ $deal->id }}">
                            <div class="min-w-0">
                                <x-filament::link :href="$details($resources['сделку'], $deal->id)">{{ $deal->title }}</x-filament::link>
                                <p>{{ $deal->client_name ?? 'Клиент не указан' }}</p>
                            </div>
                            <x-filament::badge :color="\App\Filament\CrmTableUi::color($deal->status)">{{ \App\Filament\CrmForms::dealStatuses()[$deal->status] }}</x-filament::badge>
                            <span class="text-sm font-medium tabular-nums">{{ $this->dealAmount($deal) }}</span>
                            @if($resources['задачу']::canCreate())
                                <x-filament::button size="sm" color="gray" icon="heroicon-m-plus"
                                    wire:click="mountAction('createDealTask', { deal: {{ $deal->id }} })">
                                    Создать задачу
                                </x-filament::button>
                            @endif
                        </li>
                    @empty
                        <li class="plx-empty">Нет активных сделок без запланированной задачи</li>
                    @endforelse
                </ul>
                @if($withoutAction->hasPages())
                    <x-filament::pagination :paginator="$withoutAction" wire:key="deals-without-action-pagination" />
                @endif
            </x-filament::section>
        @endif
        @if($deals !== null)
            <x-filament::section heading="Сделки и контакты">
                <ul class="day-list">
                    @forelse($deals as $deal)
                        <li>
                            <x-filament::link :href="$details($resources['сделку'],$deal->id)">{{ $deal->title }}</x-filament::link>
                            <p>{{ $deal->client_name ?? 'Клиент не указан' }} · <x-filament::badge :color="\App\Filament\CrmTableUi::color($deal->status)">{{ \App\Filament\CrmForms::dealStatuses()[$deal->status] }}</x-filament::badge></p>
                            <p>{{ $deal->action_title }}</p>
                        </li>
                    @empty <li class="plx-empty">Нет сделок с открытыми задачами</li> @endforelse
                </ul>
                <x-filament::link :href="$resources['сделку']::getUrl()">Все сделки</x-filament::link>
            </x-filament::section>
        @endif
        @if($upcoming?->isNotEmpty())
            <x-filament::section heading="Предстоящие задачи">
                <ul class="day-list">
                    @foreach($upcoming as $task)
                        <li><x-filament::link :href="$details($resources['задачу'], $task->id)">{{ $task->title }}</x-filament::link>
                            <p>{{ $task->due_at->format('d.m.Y H:i') }} · <x-filament::badge :color="\App\Filament\CrmTableUi::color($task->status)">{{ \App\Filament\CrmForms::taskStatuses()[$task->status] }}</x-filament::badge></p></li>
                    @endforeach
                </ul>
            </x-filament::section>
        @endif
        @if($delegated !== null)
            <x-filament::section heading="Поручено мной">
                <ul class="day-list">
                    @forelse($delegated as $task)
                        <li><x-filament::link :href="$details($resources['задачу'], $task->id)">{{ $task->title }}</x-filament::link>
                            <p>{{ $task->manager->name }} · <x-filament::badge :color="\App\Filament\CrmTableUi::color($task->status)">{{ \App\Filament\CrmForms::taskStatuses()[$task->status] }}</x-filament::badge> · {{ $task->due_at->format('d.m.Y H:i') }}</p></li>
                    @empty <li class="plx-empty">Поручений дизайнерам пока нет</li> @endforelse
                </ul>
                <x-filament::link :href="$resources['задачу']::getUrl('index', ['filters' => ['delegated' => ['isActive' => true]]])">Все мои поручения</x-filament::link>
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
