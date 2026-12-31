module github.com/jonobuilds/stripe-fake/go/stripefake/internal/tests

go 1.24

require (
	github.com/jonobuilds/stripe-fake/go/stripefake v0.0.0
	github.com/stripe/stripe-go/v87 v87.0.0
)

require github.com/shopspring/decimal v1.4.0 // indirect

replace github.com/jonobuilds/stripe-fake/go/stripefake => ../..
