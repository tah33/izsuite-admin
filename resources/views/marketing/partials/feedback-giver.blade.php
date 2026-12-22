{{-- On the page of a feedback template's own link (Doc 21 Phase I2a): who is
     giving it, if they say so, and - where the template asks whether they may
     be contacted - how to reach them. The last field is not shown to people:
     only a program fills it in. --}}
<div class="field">
    <label for="name">Your name <small>(you can leave it out)</small></label>
    <input id="name" name="name" maxlength="150" autocomplete="name" value="{{ old('name') }}">
</div>
@if (in_array('follow_up', $questions, true))
    <div class="field">
        <label for="contact">Your e-mail or phone <small>(only if we may contact you about it)</small></label>
        <input id="contact" name="contact" maxlength="255" value="{{ old('contact') }}">
    </div>
@endif
<div class="unseen" aria-hidden="true">
    <label for="website">Leave this empty</label>
    <input id="website" name="website" tabindex="-1" autocomplete="off">
</div>
