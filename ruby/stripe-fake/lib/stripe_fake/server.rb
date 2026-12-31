# frozen_string_literal: true

require "json"
require "net/http"
require "pathname"
require "uri"

class StripeFake
  # Finds and starts the server, once for each process, and talks to it.
  module Server
    MISSING = "stripe-fake is not installed. Run `npm install --save-dev stripe-fake` or " \
              "`composer require --dev jonobuilds/stripe-fake`, or set STRIPE_FAKE_URL to a server that runs already."

    # npm and Composer each write a script of their own for Windows, beside one that Windows cannot start.
    NAMES = Gem.win_platform? ? %w[stripe-fake.exe stripe-fake.cmd stripe-fake.bat] : %w[stripe-fake]

    LOCK = Mutex.new

    class << self
      def address
        given = ENV.fetch("STRIPE_FAKE_URL", "")
        return given.delete_suffix("/") unless given.empty?

        LOCK.synchronize { @address ||= start }
      end

      def send_request(url, key, method, path, body = nil)
        uri = URI(url)
        # The server is on this computer or near it, so a proxy for the internet has no part in this.
        http = Net::HTTP.new(uri.host, uri.port, nil)
        headers = { "Authorization" => "Bearer #{key}", "Content-Type" => "application/json" }
        answer = JSON.parse(http.send_request(method, path, body && JSON.generate(body), headers).body)
        raise Error, "stripe-fake: #{answer["error"]["message"]}" if answer["error"]

        answer
      rescue SystemCallError, IOError, Timeout::Error, JSON::ParserError => e
        raise Error, "stripe-fake did not answer #{method} #{path}: #{e.message}"
      end

      private

      def start
        program = places.find { |place| File.file?(place) } or raise Error, MISSING
        # It stops when the other end of its input closes: when this process is over, however it ends.
        input, @held = IO.pipe
        output, said = IO.pipe
        Process.detach(Process.spawn(program, "--port=0", "--stop-with-stdin", in: input, out: said))
        [input, said].each(&:close)
        line = output.gets.to_s
        line[%r{http://\S+}] or raise Error, "#{program} did not start. It said: #{line}"
      end

      def places
        nearby = Pathname.pwd.ascend.flat_map { |folder| [folder / "node_modules/.bin", folder / "vendor/bin"] }
        installed = ENV.fetch("PATH", "").split(File::PATH_SEPARATOR).reject(&:empty?)
        (nearby + installed).flat_map { |folder| NAMES.map { |name| File.join(folder, name) } }
      end
    end
  end
  private_constant :Server
end
