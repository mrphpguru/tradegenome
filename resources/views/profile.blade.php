<x-app-layout>
    <x-slot name="header">
        <h1 class="text-3xl font-bold text-gray-900">Profile Settings</h1>
        <p class="text-gray-600 text-sm mt-1">Manage your account and preferences</p>
    </x-slot>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <!-- Profile Information -->
        <div class="bg-white rounded-lg border border-gray-200 shadow-sm overflow-hidden">
            <div class="px-6 py-4 border-b border-gray-200 bg-gray-50">
                <h3 class="text-lg font-semibold text-gray-900">Profile Information</h3>
                <p class="text-gray-600 text-sm mt-1">Update your personal details</p>
            </div>
            <div class="p-6">
                @livewire('profile.update-profile-information-form')
            </div>
        </div>

        <!-- Update Password -->
        <div class="bg-white rounded-lg border border-gray-200 shadow-sm overflow-hidden">
            <div class="px-6 py-4 border-b border-gray-200 bg-gray-50">
                <h3 class="text-lg font-semibold text-gray-900">Update Password</h3>
                <p class="text-gray-600 text-sm mt-1">Change your password securely</p>
            </div>
            <div class="p-6">
                @livewire('profile.update-password-form')
            </div>
        </div>

        <!-- Delete Account -->
        <div class="lg:col-span-2 bg-white rounded-lg border border-red-200 shadow-sm overflow-hidden">
            <div class="px-6 py-4 border-b border-red-200 bg-red-50">
                <h3 class="text-lg font-semibold text-red-900">Delete Account</h3>
                <p class="text-red-700 text-sm mt-1">Permanently delete your account and all data</p>
            </div>
            <div class="p-6">
                @livewire('profile.delete-user-form')
            </div>
        </div>
    </div>
</x-app-layout>
