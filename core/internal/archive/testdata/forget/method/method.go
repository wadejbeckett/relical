package method

type thinner interface{ ForgetAll() error }

func Thin(t thinner) error { return t.ForgetAll() }
