<x-layouts.app title="Sign in">
    <div class="mx-auto max-w-sm">
        <x-card title="Sign in">
            <form method="POST" action="{{ route('login.store') }}" class="flex flex-col gap-4 p-5 text-sm">
                @csrf

                <label class="flex flex-col gap-1">
                    <span class="font-medium">Email</span>
                    <input type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username"
                        class="rounded-lg border border-neutral-300 bg-white px-3 py-2 dark:border-neutral-700 dark:bg-neutral-950">
                </label>

                <label class="flex flex-col gap-1">
                    <span class="font-medium">Password</span>
                    <input type="password" name="password" required autocomplete="current-password"
                        class="rounded-lg border border-neutral-300 bg-white px-3 py-2 dark:border-neutral-700 dark:bg-neutral-950">
                </label>

                <label class="flex items-center gap-2">
                    <input type="checkbox" name="remember" value="1">
                    <span>Keep me signed in</span>
                </label>

                <button type="submit" class="rounded-lg bg-neutral-900 px-4 py-2 font-medium text-white hover:bg-neutral-700 dark:bg-neutral-100 dark:text-neutral-900 dark:hover:bg-neutral-300">
                    Sign in
                </button>
            </form>
        </x-card>
    </div>
</x-layouts.app>
