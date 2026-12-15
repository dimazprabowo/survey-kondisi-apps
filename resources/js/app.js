import './bootstrap';
import './alpine-stores';
import Cropper from 'cropperjs';
import 'cropperjs/dist/cropper.css';

// SimpleWebAuthn browser helpers — consumed by the passkey login button and the
// passkey registration flow (spatie/laravel-passkeys blade partials call these globals).
import { startRegistration, startAuthentication } from '@simplewebauthn/browser';
window.startRegistration = startRegistration;
window.startAuthentication = startAuthentication;

window.Cropper = Cropper;

// Note: Alpine.js is already included in Livewire
// No need to import it separately to avoid multiple instances
