@extends('layouts.app')

@section('css')
    @vite('resources/css/user/user-detail.css')
@endsection

@section('content')
    <div class="detail__content">
        <div class="detail__header">
            <h1 class="content__header--item">勤怠詳細</h1>
        </div>

        <div class="form">
            <div class="form__content">
                <div class="form__group">
                    <label class="form__header" for="application-name">名前</label>
                    <div class="form__input-group">
                        <input class="form__input form__input--name readonly" id="application-name" type="text"
                            value="{{ $user->name }}" readonly>
                    </div>
                </div>

                <div class="form__group">
                    <label class="form__header">日付</label>
                    <div class="form__input-group">
                        <input class="form__input form__input--date readonly" type="text" value="{{ $data['year'] }}"
                            readonly>
                        <input class="form__input form__input--date readonly" type="text" value="{{ $data['date'] }}"
                            readonly>
                    </div>
                </div>

                <div class="form__group">
                    <label class="form__header">出勤・退勤</label>
                    <div class="form__input-group">
                        <input class="form__input readonly" type="text" value="{{ $data['clock_in'] }}" readonly>
                        <p>〜</p>
                        <input class="form__input readonly" type="text" value="{{ $data['clock_out'] }}" readonly>
                    </div>
                </div>

                @forelse ($data['breaks'] as $index => $break)
                    <div class="form__group">
                        <label class="form__header">
                            {{ $index === 0 ? '休憩' : '休憩' . ($index + 1) }}
                        </label>
                        <div class="form__input-group">
                            <input class="form__input readonly" type="text" value="{{ $break['break_in'] }}" readonly>
                            <p>〜</p>
                            <input class="form__input readonly" type="text" value="{{ $break['break_out'] }}" readonly>
                        </div>
                    </div>
                @empty
                    <div class="form__group">
                        <label class="form__header">休憩</label>
                        <div class="form__input-group">
                            <input class="form__input readonly" type="text" value="" readonly>
                            <p>〜</p>
                            <input class="form__input readonly" type="text" value="" readonly>
                        </div>
                    </div>
                @endforelse

                <div class="form__group">
                    <label class="form__header" for="application-comment">備考</label>
                    <div class="form__input-group">
                        <textarea class="form__textarea readonly" id="application-comment"
                            readonly>{{ $data['comment'] }}</textarea>
                    </div>
                </div>
            </div>

            <div class="form__button">
                <p class="readonly-message">{{ $data['approval_status'] }}</p>
            </div>
        </div>
    </div>
@endsection