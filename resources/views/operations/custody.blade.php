@php($custody = $record['operations']['custody'] ?? ['sessions'=>[], 'can_receive'=>false])
@if($custody['sessions'] !== [] || $custody['can_receive'])
<x-ui.section title="نگهداری و تحویل اثر">
    <p>رسید ورود و خروج، وضعیت واقعی نگهداری را ثبت می‌کنند. پایان کارشناسی به‌تنهایی به معنای تحویل اثر نیست.</p>
    @foreach($custody['sessions'] as $session)
        <section class="ui-detail-card" aria-labelledby="custody-session-{{ $session['id'] }}">
            <h3 class="ui-detail-heading" id="custody-session-{{ $session['id'] }}">نوبت امانت {{ $session['id'] }} <x-ui.badge :variant="$session['state'] === 'held' ? 'info' : 'secondary'">{{ $session['state'] === 'held' ? 'نزد راوی' : 'تحویل‌شده' }}</x-ui.badge></h3>
            <dl class="ui-detail-list">
                <div class="ui-detail-item"><dt>محل فعلی ثبت‌شده</dt><dd>{{ $session['location'] }}</dd></div>
                <div class="ui-detail-item"><dt>زمان دریافت</dt><dd><time datetime="{{ $session['received_at'] }}">{{ app(\App\Support\DatePresenter::class)->dateTime(\Carbon\CarbonImmutable::parse($session['received_at'])) }}</time></dd></div>
                @if($session['closed_at'])<div class="ui-detail-item"><dt>زمان تحویل نهایی</dt><dd><time datetime="{{ $session['closed_at'] }}">{{ app(\App\Support\DatePresenter::class)->dateTime(\Carbon\CarbonImmutable::parse($session['closed_at'])) }}</time></dd></div>@endif
            </dl>
            @foreach($session['movements'] as $movement)
                <x-ui.record-row>
                    <a href="{{ route('appraisal.operations.custody.receipt', ['case'=>$record['id'], 'session'=>$session['id'], 'movement'=>$movement['id']]) }}">{{ $movement['kind'] === 'receipt' ? 'رسید ورود' : 'رسید خروج' }} <bdi>{{ $movement['receipt_no'] }}</bdi></a>
                    @if($movement['condition']['has_discrepancy'] ?? false)<x-ui.badge variant="warning">مغایرت ثبت شده</x-ui.badge>@endif
                </x-ui.record-row>
            @endforeach

            @if($session['can_authorize'])
                @php($context = 'custody:authorize:'.$session['id']) @php($recover = old('_custody_context') === $context)
                <details @if($recover) open @endif><summary>صدور مجوز تحویل نهایی</summary>
                    <form method="POST" action="{{ route('appraisal.operations.custody.authorize', ['case'=>$record['id'], 'session'=>$session['id']]) }}" class="ui-form-stack">
                        @include('appraisal::operations.custody-command')
                        <p>مجوز، اجازه تحویل به شخص مشخص است؛ صدور آن، خروج واقعی اثر محسوب نمی‌شود.</p>
                        <x-ui.input name="recipient[name]" :id="'custody-recipient-name-'.$session['id']" label="نام دریافت‌کننده مجاز" :value="$recover ? old('recipient.name', '') : ''" :old-input="false" maxlength="150" required />
                        <x-ui.input name="recipient[reference]" :id="'custody-recipient-reference-'.$session['id']" label="مرجع شناسایی دریافت‌کننده مجاز" :value="$recover ? old('recipient.reference', '') : ''" :old-input="false" maxlength="150" required />
                        <x-ui.textarea name="reason" :id="'custody-authorization-reason-'.$session['id']" label="مبنای اختیار دریافت‌کننده و دلیل مجوز خروج" :value="$recover ? old('reason', '') : ''" :old-input="false" maxlength="10000" required />
                        <x-ui.input type="datetime-local" step="1" name="valid_until" :id="'custody-expiry-'.$session['id']" label="اعتبار مجوز تا" :hint="'تاریخ میلادی و ساعت محلی '.app(\App\Support\DatePresenter::class)->timezone()" :value="$recover ? old('valid_until', '') : ''" :old-input="false" required />
                        <x-ui.button type="submit" variant="secondary">ثبت مجوز تحویل نهایی</x-ui.button>
                    </form>
                </details>
            @endif
            @foreach($session['authorizations'] as $authorization)
                <div class="ui-detail-card">
                    <h4 class="ui-detail-heading">مجوز خروج {{ $authorization['id'] }}</h4>
                    @if($authorization['valid_until'])<p>اعتبار تا <time datetime="{{ $authorization['valid_until'] }}">{{ app(\App\Support\DatePresenter::class)->dateTime(\Carbon\CarbonImmutable::parse($authorization['valid_until'])) }}</time></p>@endif
                    @if($authorization['expired'])<p role="status">مهلت مجوز گذشته است. فقط تحویلی که واقعاً در بازه اعتبار رخ داده، با زمان واقعی قابل ثبت است؛ برای تحویل جدید مجوز را لغو و مجوز تازه صادر کنید.</p>@endif
                    @if($authorization['recipient'])<p>دریافت‌کننده: {{ $authorization['recipient']['name'] }} · {{ $authorization['recipient']['reference'] }}</p>@endif
                    @if($authorization['reason'])<p>{{ $authorization['reason'] }}</p>@endif
                    @if($authorization['can_release'])
                        @php($context = 'custody:release:'.$authorization['id']) @php($recover = old('_custody_context') === $context)
                        <details @if($recover) open @endif><summary>ثبت تحویل واقعی و صدور رسید خروج</summary>
                            <form method="POST" action="{{ route('appraisal.operations.custody.release', ['case'=>$record['id'], 'session'=>$session['id'], 'authorization'=>$authorization['id']]) }}" class="ui-form-stack">
                                @include('appraisal::operations.custody-command')
                                @include('appraisal::operations.custody-facts', ['incoming'=>false, 'factPrefix'=>'custody-out-'.$authorization['id']])
                                <p>این اقدام، تحویل واقعی اثر به دریافت‌کننده مجاز را ثبت می‌کند. در صورت آسیب یا اختلاف، همان وضعیت واقعی و شرح شاهد را وارد کنید.</p>
                                <x-ui.button type="submit">ثبت خروج واقعی اثر</x-ui.button>
                            </form>
                        </details>
                    @endif
                    @if($authorization['can_revoke'])
                        @php($context = 'custody:revoke:'.$authorization['id']) @php($recover = old('_custody_context') === $context)
                        <details @if($recover) open @endif><summary>لغو مجوز استفاده‌نشده</summary>
                            <form method="POST" action="{{ route('appraisal.operations.custody.revoke', ['case'=>$record['id'], 'session'=>$session['id'], 'authorization'=>$authorization['id']]) }}" class="ui-form-stack">
                                @include('appraisal::operations.custody-command')
                                <x-ui.textarea name="reason" :id="'custody-revoke-reason-'.$authorization['id']" label="دلیل لغو مجوز" :value="$recover ? old('reason', '') : ''" :old-input="false" maxlength="10000" required />
                                <x-ui.button type="submit" variant="secondary">لغو مجوز خروج</x-ui.button>
                            </form>
                        </details>
                    @endif
                </div>
            @endforeach

            @foreach($session['discrepancies'] as $discrepancy)
                <div class="ui-detail-card">
                    <h4 class="ui-detail-heading">پیگیری مغایرت {{ $discrepancy['id'] }} <x-ui.badge :variant="$discrepancy['state'] === 'open' ? 'warning' : 'secondary'">{{ $discrepancy['state'] === 'open' ? 'در حال رسیدگی' : 'بررسی ثبت شده' }}</x-ui.badge></h4>
                    <p>{{ $discrepancy['description'] }}</p>
                    @if($discrepancy['resolution'])<p>{{ $discrepancy['resolution'] }}</p>@endif
                    @if($discrepancy['can_resolve'])
                        @php($context = 'custody:resolve:'.$discrepancy['id']) @php($recover = old('_custody_context') === $context)
                        <details @if($recover) open @endif><summary>ثبت نتیجه بررسی اداری</summary>
                            <form method="POST" action="{{ route('appraisal.operations.custody.discrepancies.resolve', ['case'=>$record['id'], 'session'=>$session['id'], 'discrepancy'=>$discrepancy['id']]) }}" class="ui-form-stack">
                                @include('appraisal::operations.custody-command')
                                <x-ui.textarea name="resolution" :id="'custody-resolution-'.$discrepancy['id']" label="یافته‌ها، مستندات بررسی و نتیجه پیگیری اداری" hint="این ثبت، سند تحویل را تغییر نمی‌دهد و به‌تنهایی تعیین خسارت یا تسویه حقوقی نیست." :value="$recover ? old('resolution', '') : ''" :old-input="false" maxlength="10000" required />
                                <x-ui.button type="submit" variant="secondary">ثبت نتیجه بررسی</x-ui.button>
                            </form>
                        </details>
                    @endif
                </div>
            @endforeach
            @if($session['can_open_discrepancy'])
                @php($context = 'custody:discrepancy:'.$session['id']) @php($recover = old('_custody_context') === $context)
                <details @if($recover) open @endif><summary>ثبت مغایرت تازه برای پیگیری</summary>
                    <form method="POST" action="{{ route('appraisal.operations.custody.discrepancies.open', ['case'=>$record['id'], 'session'=>$session['id']]) }}" class="ui-form-stack">
                        @include('appraisal::operations.custody-command')
                        <x-ui.select name="movement_id" :id="'custody-movement-'.$session['id']" label="رسید مرتبط (اختیاری)">
                            <option value="">مربوط به کل نوبت امانت</option>
                            @foreach($session['movements'] as $movement)<option value="{{ $movement['id'] }}" @selected($recover && (string)old('movement_id') === (string)$movement['id'])>{{ $movement['receipt_no'] }}</option>@endforeach
                        </x-ui.select>
                        <x-ui.textarea name="description" :id="'custody-discrepancy-'.$session['id']" label="شرح مغایرت و مستندات" :value="$recover ? old('description', '') : ''" :old-input="false" maxlength="10000" required />
                        <x-ui.select name="assigned_to" :id="'custody-reviewer-'.$session['id']" label="مسئول رسیدگی" required>
                            <option value="">انتخاب کنید</option>
                            @foreach($custody['reviewers'] as $candidate)<option value="{{ $candidate['id'] }}" @selected($recover && (string)old('assigned_to') === (string)$candidate['id'])>{{ $candidate['label'] }}</option>@endforeach
                        </x-ui.select>
                        <x-ui.button type="submit" variant="secondary" :disabled="$custody['reviewers'] === []">ثبت مغایرت</x-ui.button>
                    </form>
                </details>
            @endif
        </section>
    @endforeach
    @if($custody['can_receive'])
        @php($context = 'custody:receive:'.$record['id']) @php($recover = old('_custody_context') === $context)
        <details @if($recover) open @endif><summary>ثبت دریافت واقعی اثر و صدور رسید ورود</summary>
            <form method="POST" action="{{ route('appraisal.operations.custody.receive', ['case'=>$record['id']]) }}" class="ui-form-stack">
                @include('appraisal::operations.custody-command')
                <p>پس از تحویل فیزیکی اثر به مجموعه، مشخصات واقعی تحویل را وارد کنید. صرف هماهنگی یا انتخاب روش بازدید، دریافت اثر نیست.</p>
                @include('appraisal::operations.custody-facts', ['incoming'=>true, 'factPrefix'=>'custody-in-'.$record['id']])
                <x-ui.button type="submit">ثبت دریافت واقعی و صدور رسید</x-ui.button>
            </form>
        </details>
    @endif
</x-ui.section>
@endif
