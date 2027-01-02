@extends('panel.layout.settings', ['layout' => 'wide'])
@section('title', __('Groq Settings'))
@section('titlebar_actions', '')
@section('titlebar_subtitle', __('Groq API key is used for chatbot replies (OpenAI-compatible)'))

@section('settings')
	<form id="settings_form" method="POST" action="{{ route('dashboard.admin.settings.groq.save') }}">
		@csrf
		<h3 class="mb-[25px] text-[20px]">{{ __('إعدادات Groq') }}</h3>
		<div class="row">
			<div class="col-md-12">
				<div class="mb-3">
					<label class="form-label" for="groq_api_secret">{{ __('مفتاح Groq API') }}</label>
					<input class="form-control" id="groq_api_secret" type="password" name="groq_api_secret"
						value="{{ $app_is_demo ? '*********************' : setting('groq_api_secret') }}" required>
					<x-alert class="mt-2">
						<p>{{ __('احصل على المفتاح من console.groq.com — يُستخدم لردود روبوت المحادثة بالعربية والإنجليزية.') }}</p>
					</x-alert>
					<a class="btn btn-primary mb-2 mt-2 w-full" href="{{ route('dashboard.admin.settings.groq.test') }}" target="_blank">
						{{ __('بعد الحفظ، اضغط هنا لاختبار المفتاح') }}
					</a>
				</div>
			</div>
			<div class="col-md-12">
				<div class="mb-3">
					<label class="form-label" for="groq_default_model">{{ __('النموذج الافتراضي') }}</label>
					<select class="form-control" id="groq_default_model" name="groq_default_model">
						@foreach (['openai/gpt-oss-120b' => 'Groq GPT-OSS 120B', 'openai/gpt-oss-20b' => 'Groq GPT-OSS 20B'] as $value => $label)
							<option value="{{ $value }}" @selected(setting('groq_default_model', 'openai/gpt-oss-120b') === $value)>{{ $label }}</option>
						@endforeach
					</select>
				</div>
			</div>
			<button class="btn btn-primary w-full" id="settings_button" form="settings_form">{{ __('Save') }}</button>
		</div>
	</form>
@endsection
