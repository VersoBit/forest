import { Button } from '@/components/forest/button';
import { Checkbox } from '@/components/forest/checkbox';
import { Field } from '@/components/forest/field';
import { Input } from '@/components/forest/input';
import AuthLayout, { AuthLink, AuthStatus } from '@/layouts/auth-layout';
import { type SharedData } from '@/types';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { type FormEventHandler } from 'react';

interface LoginProps {
    status?: string;
    canResetPassword: boolean;
    /** Token of the invitation link that sent the guest here: Sign up carries it. */
    invitation?: string | null;
}

export default function Login({ status, canResetPassword, invitation }: LoginProps) {
    const { registration } = usePage<SharedData>().props;
    const { data, setData, post, processing, errors, reset } = useForm({ email: '', password: '', remember: false });

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        post(route('login'), { onFinish: () => reset('password') });
    };

    return (
        <AuthLayout
            title="Log in to Forest"
            description="Welcome back."
            footer={
                registration !== 'closed' && (
                    <>
                        Don't have an account? <AuthLink href={route('register', invitation ? { invitation } : {})}>Sign up</AuthLink>
                    </>
                )
            }
        >
            <Head title="Log in" />
            {status && <AuthStatus>{status}</AuthStatus>}
            <form className="grid gap-4" onSubmit={submit}>
                <Field label="Email address" error={errors.email}>
                    <Input
                        type="email"
                        required
                        autoFocus
                        autoComplete="email"
                        value={data.email}
                        onChange={(event) => setData('email', event.target.value)}
                        placeholder="you@company.com"
                    />
                </Field>
                <Field
                    label="Password"
                    error={errors.password}
                    aside={
                        canResetPassword && (
                            <Link href={route('password.request')} className="text-fg-muted hover:text-fg rounded-sm text-xs">
                                Forgot password?
                            </Link>
                        )
                    }
                >
                    <Input
                        type="password"
                        required
                        autoComplete="current-password"
                        value={data.password}
                        onChange={(event) => setData('password', event.target.value)}
                    />
                </Field>
                <Field inline label={<span className="text-fg-muted font-normal">Remember me</span>}>
                    <Checkbox name="remember" checked={data.remember} onCheckedChange={(checked) => setData('remember', checked === true)} />
                </Field>
                <Button variant="primary" type="submit" className="w-full" loading={processing}>
                    Log in
                </Button>
            </form>
        </AuthLayout>
    );
}
