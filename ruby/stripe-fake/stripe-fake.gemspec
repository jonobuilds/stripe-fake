# frozen_string_literal: true

Gem::Specification.new do |spec|
  spec.name = "stripe-fake"
  spec.version = "0.2.0"
  spec.summary = "A Stripe that remembers, for the tests of Ruby applications. Experimental."
  spec.authors = ["Jonathan MacGregor"]
  spec.license = "MIT"
  spec.homepage = "https://jonobuilds.github.io/stripe-fake/"
  spec.metadata = {
    "source_code_uri" => "https://github.com/jonobuilds/stripe-fake",
    "rubygems_mfa_required" => "true"
  }
  spec.required_ruby_version = ">= 3.1"
  spec.files = Dir["lib/**/*.rb"] + %w[LICENSE README.md]
end
